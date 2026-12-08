<?php

namespace App\Console\Commands;

use App\Models\Rental;
use App\Shared\Enums\RentalStatus;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Reports active rentals whose end date has passed.
 *
 * Strictly read-only: it never changes rental status, prices or fines, so it
 * is safe to run any number of times.
 */
class CheckOverdueRentals extends Command
{
    protected $signature = 'rentals:check-overdue';

    protected $description = 'Log a summary of active rentals past their expected return date (read-only)';

    public function handle(): int
    {
        $today = now()->startOfDay();

        $query = Rental::query()
            ->where('status', RentalStatus::ACTIVE->value)
            ->whereDate('end_date', '<', $today->toDateString());

        $count = (clone $query)->count();
        $oldestEndDate = (clone $query)->min('end_date');

        $summary = [
            'checked_at' => now()->toIso8601String(),
            'overdue_count' => $count,
            'oldest_end_date' => $oldestEndDate ? substr((string) $oldestEndDate, 0, 10) : null,
            'max_days_overdue' => $oldestEndDate ? (int) Carbon::parse(substr((string) $oldestEndDate, 0, 10))->diffInDays($today) : 0,
            'rental_ids' => (clone $query)
                ->orderBy('end_date')
                ->limit((int) config('rental.overdue_log_id_limit'))
                ->pluck('id')
                ->all(),
        ];

        Log::info('Overdue rentals check', $summary);
        $this->info("Overdue active rentals: {$count}");

        return self::SUCCESS;
    }
}
