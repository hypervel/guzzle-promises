<?php

declare(strict_types=1);

namespace GuzzleHttp\Promise;

/**
 * Represents a promise that iterates over many promises and invokes
 * side-effect functions in the process.
 *
 * @template TKey of array-key
 * @template TValue
 * @template TReason
 *
 * @implements PromisorInterface<mixed, mixed>
 *
 * @final
 */
class EachPromise implements PromisorInterface
{
    use NonSerializableTrait;

    /** @var array<int, PromiseInterface<mixed, mixed>>|null */
    private ?array $pending = [];

    private int $nextPendingIndex = 0;

    /** @var \Iterator<TKey, TValue|PromiseInterface<TValue, TReason>>|null */
    private ?\Iterator $iterable;

    /** @var (callable(int): int)|int|null */
    private $concurrency;

    /** @var (callable(TValue, TKey, PromiseInterface<mixed, mixed>): mixed)|null */
    private $onFulfilled;

    /** @var (callable(TReason, TKey, PromiseInterface<mixed, mixed>): mixed)|null */
    private $onRejected;

    /** @var Promise<mixed, mixed>|null */
    private ?Promise $aggregate = null;

    private bool $refilling = false;

    private bool $cursorConsumed = false;

    /**
     * Configuration hash can include the following key value pairs:
     *
     * - fulfilled: (callable) Invoked when a promise fulfills. The function
     *   is invoked with three arguments: the fulfillment value, the index
     *   position from the iterable list of the promise, and the aggregate
     *   promise that manages all of the promises. The aggregate promise may
     *   be resolved from within the callback to short-circuit the promise.
     * - rejected: (callable) Invoked when a promise is rejected. The
     *   function is invoked with three arguments: the rejection reason, the
     *   index position from the iterable list of the promise, and the
     *   aggregate promise that manages all of the promises. The aggregate
     *   promise may be resolved from within the callback to short-circuit
     *   the promise.
     * - concurrency: (integer) Pass this configuration option to limit the
     *   allowed number of outstanding concurrently executing promises,
     *   creating a capped pool of promises. There is no limit by default.
     *
     * @param iterable<TKey, TValue|PromiseInterface<TValue, TReason>> $iterable Promises or values to iterate.
     * @param array{
     *     fulfilled?: callable(TValue, TKey, PromiseInterface<mixed, mixed>): mixed,
     *     rejected?: callable(TReason, TKey, PromiseInterface<mixed, mixed>): mixed,
     *     concurrency?: int|(callable(int): int)
     * } $config Configuration options
     */
    public function __construct(iterable $iterable, array $config = [])
    {
        $this->iterable = Create::iterFor($iterable);

        if (isset($config['concurrency'])) {
            $this->concurrency = $config['concurrency'];
        }

        if (isset($config['fulfilled'])) {
            $this->onFulfilled = $config['fulfilled'];
        }

        if (isset($config['rejected'])) {
            $this->onRejected = $config['rejected'];
        }
    }

    /**
     * @return PromiseInterface<mixed, mixed>
     */
    public function promise(): PromiseInterface
    {
        if ($this->aggregate) {
            return $this->aggregate;
        }

        try {
            $this->createPromise();
            $this->iterable->rewind();
            $this->refillPending();
            if (!$this->pending && $this->aggregate->getState() === PromiseInterface::PENDING) {
                Utils::queue()->add(function (): void {
                    if ($this->aggregate->getState() !== PromiseInterface::PENDING) {
                        return;
                    }

                    try {
                        $this->checkIfFinished();
                    } catch (\Throwable $e) {
                        $this->rejectIfPending($e);
                    }
                });
            }
        } catch (\Throwable $e) {
            $this->rejectIfPending($e);
        }

        return $this->aggregate;
    }

    private function createPromise(): void
    {
        $this->aggregate = new Promise(function (): void {
            while (true) {
                if ($this->checkIfFinished()) {
                    return;
                }
                reset($this->pending);
                // Consume a potentially fluctuating list of promises while
                // ensuring that indexes are maintained (precluding array_shift).
                while ($promise = current($this->pending)) {
                    next($this->pending);
                    $promise->wait();
                    if ($this->aggregate->getState() !== PromiseInterface::PENDING) {
                        return;
                    }
                }
                // Refill and re-sweep; give up only when nothing remains.
                $this->refillPending();
                if ($this->aggregate->getState() !== PromiseInterface::PENDING || !$this->pending) {
                    return;
                }
            }
        });

        // Clear the references when the promise is resolved.
        $clearFn = function (): void {
            $this->iterable = $this->concurrency = $this->pending = null;
            $this->onFulfilled = $this->onRejected = null;
            $this->nextPendingIndex = 0;
        };

        $this->aggregate->then($clearFn, $clearFn);
    }

    private function refillPending(): void
    {
        // Hypervel guards the entire refill. Even then() or the concurrency
        // callback can run the queue while we're registering an item.
        if ($this->refilling || $this->iterable === null) {
            return;
        }

        $this->refilling = true;

        try {
            $limit = $this->concurrency ?: null;
            if ($limit !== null && is_callable($limit)) {
                // Check for exhaustion before asking for more slots on an empty pool.
                if (!$this->pending && $this->cursorConsumed) {
                    $this->iterable->next();
                    $this->cursorConsumed = false;
                    if ($this->aggregate->getState() !== PromiseInterface::PENDING || $this->checkIfFinished()) {
                        return;
                    }
                }
                $limit = $limit(count($this->pending));
                if (State::isSettled($this->aggregate)) {
                    return;
                }
            }

            // next() may start a request. Wait for room in the new window.
            while ($limit === null || count($this->pending) < $limit) {
                if ($this->cursorConsumed) {
                    $this->iterable->next();
                    $this->cursorConsumed = false;
                    if ($this->aggregate->getState() !== PromiseInterface::PENDING) {
                        return;
                    }
                }

                if (!$this->iterable->valid()) {
                    // Later appends belong to an explicit recursive pass.
                    $this->iterable = null;
                    if (!$this->pending && $this->nextPendingIndex > 0 && $this->aggregate->getState() === PromiseInterface::PENDING) {
                        $this->aggregate->resolve(null);
                    }

                    return;
                }

                $value = $this->iterable->current();
                $this->cursorConsumed = true;
                if (!$this->enqueue($value)) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            $this->rejectIfPending($e);
        } finally {
            $this->refilling = false;
        }
    }

    /** @param TValue|PromiseInterface<TValue, TReason> $value */
    private function enqueue($value): bool
    {
        if ($this->aggregate->getState() !== PromiseInterface::PENDING) {
            return false;
        }

        if (is_object($value)) {
            // Only the exact wrapper's wait() is a plain read. Subclasses
            // and third-party promises must still control their own then().
            if ($value::class === FulfilledPromise::class) {
                $value = $value->wait();
            } elseif (!$value instanceof PromiseInterface && method_exists($value, 'then')) {
                $value = Create::promiseFor($value);
                if (State::isSettled($this->aggregate)) {
                    return false;
                }
            }
        }

        $key = $this->iterable->key();
        if (State::isSettled($this->aggregate)) {
            return false;
        }

        // Iterable keys may not be unique, so we use a counter to
        // guarantee uniqueness
        $idx = $this->nextPendingIndex++;

        // Plain inputs can only fulfill. Hypervel queues one task without
        // creating a temporary wrapper and an unused rejection handler.
        if (!$value instanceof PromiseInterface) {
            $queue = Utils::queue();
            $pending = new Promise([$queue, 'run']);
            $this->pending[$idx] = $pending;
            $queue->add(function () use ($pending, $idx, $key, $value): void {
                if ($pending->getState() !== PromiseInterface::PENDING) {
                    return;
                }

                $this->step($idx, $key, $value, $this->onFulfilled);
                if (State::isPending($pending)) {
                    $pending->resolve(null);
                }
            });

            return State::isPending($this->aggregate);
        }

        // Reserve the slot first. A third-party then() can run the callback
        // before returning its child, in which case step() already removed it.
        $this->pending[$idx] = $value;
        $pending = $value->then(
            // Only the built-in rejection always discards this callback.
            $value::class === RejectedPromise::class ? null : function ($value) use ($idx, $key): void {
                $this->step($idx, $key, $value, $this->onFulfilled);
            },
            function ($reason) use ($idx, $key): void {
                $this->step($idx, $key, $reason, $this->onRejected);
            }
        );
        $accepting = State::isPending($this->aggregate);
        if ($accepting && isset($this->pending[$idx])) {
            $this->pending[$idx] = $pending;
        }

        return $accepting;
    }

    private function rejectIfPending(\Throwable $e): void
    {
        if ($this->aggregate->getState() === PromiseInterface::PENDING) {
            $this->aggregate->reject($e);
        }
    }

    /**
     * @param TKey           $key
     * @param TValue|TReason $value
     * @param callable|null  $callback
     */
    private function step(int $idx, $key, $value, $callback): void
    {
        if ($this->aggregate->getState() !== PromiseInterface::PENDING) {
            return;
        }

        // Hypervel forwards callback and refill errors to the aggregate.
        // Otherwise only the internal child rejects when the queue runs.
        try {
            if ($callback) {
                $callback($value, $key, $this->aggregate);
                if (State::isSettled($this->aggregate)) {
                    return;
                }
            }

            unset($this->pending[$idx]);
            if ($this->iterable !== null) {
                $this->refillPending();
            } elseif (!$this->pending) {
                $this->aggregate->resolve(null);
            }
        } catch (\Throwable $e) {
            $this->rejectIfPending($e);
        }
    }

    /** @phpstan-impure */
    private function checkIfFinished(): bool
    {
        if (!$this->pending && ($this->iterable === null || !$this->iterable->valid())) {
            // Resolve the promise if there's nothing left to do.
            $this->aggregate->resolve(null);

            return true;
        }

        return false;
    }
}
