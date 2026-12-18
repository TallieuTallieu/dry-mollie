<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderLock;

/**
 * dry-ecommerce's real {@see OrderLock}, run() and its nesting untouched,
 * over the statements it documents as test seams: each one is kept in
 * order, and the locking read answers from the rows the test put in the
 * "table". As dry-ecommerce's own test double does — the statements need
 * a live MySQL connection.
 */
final class RecordingOrderLock extends OrderLock
{
    /**
     * The statements sent, in order: `isolate`, `begin`, `lock <id>`,
     * `commit`, `rollback`.
     *
     * @var list<string>
     */
    public array $calls = [];

    /**
     * The rows a lock can find, by id.
     *
     * @var array<int, Order>
     */
    public array $orders = [];

    /**
     * The class each lock read its row as, in order.
     *
     * @var list<class-string<Order>>
     */
    public array $classes = [];

    /**
     * @param Order ...$orders The rows the lock reads, by their id.
     */
    public function __construct(Order ...$orders)
    {
        parent::__construct();

        foreach ($orders as $order) {
            $this->orders[(int) $order->id] = $order;
        }
    }

    /**
     * @param int $id
     * @param class-string<Order> $class
     * @return Order|null
     */
    protected function lock(int $id, string $class = Order::class): ?Order
    {
        $this->calls[] = 'lock ' . $id;
        $this->classes[] = $class;

        return $this->orders[$id] ?? null;
    }

    /**
     * @return void
     */
    protected function isolate(): void
    {
        $this->calls[] = 'isolate';
    }

    /**
     * @return void
     */
    protected function begin(): void
    {
        $this->calls[] = 'begin';
    }

    /**
     * @return void
     */
    protected function commit(): void
    {
        $this->calls[] = 'commit';
    }

    /**
     * @return void
     */
    protected function rollback(): void
    {
        $this->calls[] = 'rollback';
    }
}
