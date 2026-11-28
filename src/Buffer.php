<?php

namespace AutoHeal\Laravel;

/**
 * Holds the events of one request, job or command until they are flushed. Further events are
 * dropped and counted, so an error storm cannot grow memory without bound. While the quota hold
 * lasts, exceptions, error logs and deployments are dropped and counted too, so they cannot take
 * the places of heartbeats and health checks.
 */
final class Buffer
{
    public const CAPACITY = 50;

    /** @var list<array<string, mixed>> */
    private array $events = [];

    private int $dropped = 0;

    public function __construct(private QuotaHold $quotaHold)
    {
    }

    public function isFull(): bool
    {
        return count($this->events) >= self::CAPACITY;
    }

    /**
     * True while events of this type are held back for the monthly quota.
     */
    public function holdsBack(string $type): bool
    {
        return $this->quotaHold->holds($type);
    }

    public function countDropped(): void
    {
        $this->dropped++;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    public function push(array $event): void
    {
        if ($this->isFull() || (is_string($event['type'] ?? null) && $this->holdsBack($event['type']))) {
            $this->countDropped();

            return;
        }

        $this->events[] = $event;
    }

    public function dropped(): int
    {
        return $this->dropped;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * @return array{events: list<array<string, mixed>>, dropped: int}
     */
    public function drain(): array
    {
        $drained = ['events' => $this->events, 'dropped' => $this->dropped];

        $this->events = [];
        $this->dropped = 0;

        return $drained;
    }
}
