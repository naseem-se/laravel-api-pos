<?php

namespace App\Support;

use Carbon\CarbonInterface;

// When a dish or category is served. Days are 1 (Monday) to 7; times are the restaurant's own clock.
// shortcut: one set of hours for all its days, add rows per day if a restaurant needs two.
class ServingTimes
{
    private const DAY_NAMES = [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    public function __construct(private array $days, private ?string $from, private ?string $to) {}

    /** Nothing set on the model means: no limits of its own. */
    public static function of($model): ?self
    {
        return $model->serve_days || $model->serve_from
            ? new self($model->serve_days ?: range(1, 7), $model->serve_from, $model->serve_to)
            : null;
    }

    public static function rules(): array
    {
        return [
            'serve_days' => ['nullable', 'array'],
            'serve_days.*' => ['integer', 'between:1,7', 'distinct'],
            'serve_from' => ['nullable', 'required_with:serve_to', 'date_format:H:i', 'different:serve_to'],
            'serve_to' => ['nullable', 'required_with:serve_from', 'date_format:H:i'],
        ];
    }

    public function includes(CarbonInterface $now): bool
    {
        $isToday = in_array($now->dayOfWeekIso, $this->days);
        $time = $now->format('H:i');

        if (! $this->from) {
            return $isToday;
        }
        if ($this->from < $this->to) {
            return $isToday && $time >= $this->from && $time < $this->to;
        }

        // Past midnight: the early hours belong to the day before.
        return ($isToday && $time >= $this->from)
            || ($time < $this->to && in_array($now->copy()->subDay()->dayOfWeekIso, $this->days));
    }

    public function text(): string
    {
        $days = count($this->days) === 7 ? '' : implode(', ', array_intersect_key(self::DAY_NAMES, array_flip($this->days)));

        return trim($days.($this->from ? " {$this->from} to {$this->to}" : '')) ?: 'Always';
    }
}
