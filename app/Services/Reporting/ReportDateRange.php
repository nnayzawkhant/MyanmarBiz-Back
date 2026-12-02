<?php

namespace App\Services\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final readonly class ReportDateRange
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $period,
    ) {}

    /** @param array<string, mixed> $filters */
    public static function fromFilters(array $filters): self
    {
        $period = $filters['period'] ?? 'this_month';
        $today = CarbonImmutable::today();

        if (isset($filters['month']) && ! isset($filters['period'])) {
            $month = CarbonImmutable::createFromFormat('!Y-m', $filters['month']);
            if (! $month || $month->format('Y-m') !== $filters['month']) {
                throw ValidationException::withMessages([
                    'month' => ['The month must use YYYY-MM format.'],
                ]);
            }

            return new self($month->startOfMonth(), $month->endOfMonth(), 'custom');
        }

        if (isset($filters['from_date'], $filters['to_date']) && ! isset($filters['period'])) {
            $period = 'custom';
        }

        if ($period === 'custom') {
            if (! isset($filters['from_date'], $filters['to_date'])) {
                throw ValidationException::withMessages([
                    'from_date' => ['Custom reports require both from_date and to_date.'],
                ]);
            }
            $from = CarbonImmutable::parse($filters['from_date'])->startOfDay();
            $to = CarbonImmutable::parse($filters['to_date'])->endOfDay();
            if ($to->lessThan($from)) {
                throw ValidationException::withMessages([
                    'to_date' => ['The end date must be on or after the start date.'],
                ]);
            }

            return new self($from, $to, $period);
        }

        [$from, $to] = match ($period) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'this_week' => [$today->startOfWeek(), $today->endOfWeek()],
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()],
            'last_month' => [$today->subMonth()->startOfMonth(), $today->subMonth()->endOfMonth()],
            default => throw ValidationException::withMessages([
                'period' => ['Select a supported report period or custom.'],
            ]),
        };

        return new self($from->startOfDay(), $to->endOfDay(), $period);
    }

    /** @return array{from_date: string, to_date: string, period: string} */
    public function toArray(): array
    {
        return [
            'from_date' => $this->from->toDateString(),
            'to_date' => $this->to->toDateString(),
            'period' => $this->period,
        ];
    }
}
