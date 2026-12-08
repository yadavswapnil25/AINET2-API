<?php

namespace App\Console\Commands;

use App\Models\Drf;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Until December 2026 the DRF form saved AINET 2027 (10th conference)
 * registrations as "9th_conference". This moves those records to the current
 * conference. Shows what it would do unless --apply is given.
 *
 *   php artisan drf:move-to-current-conference --from=2026-09-11
 *   php artisan drf:move-to-current-conference --from=2026-09-11 --apply
 *   php artisan drf:move-to-current-conference --all --apply
 */
class MoveDrfToCurrentConference extends Command
{
    protected $signature = 'drf:move-to-current-conference
        {--from= : Move 9th-conference registrations created on or after this date (YYYY-MM-DD)}
        {--all : Move every 9th-conference registration}
        {--apply : Make the change (without it, only show what would change)}
        {--force : With --apply, do not ask for confirmation}';

    protected $description = 'Move DRF registrations wrongly saved as 9th conference to the current (10th) conference';

    private const OLD = '9th_conference';

    public function handle(): int
    {
        $from = $this->option('from');
        if (! $this->option('all') && ! $from) {
            $this->error('Give --from=YYYY-MM-DD (registrations created on or after that date) or --all.');
            $this->showByMonth();

            return self::INVALID;
        }
        if ($from) {
            try {
                $from = Carbon::createFromFormat('Y-m-d', $from)->startOfDay();
            } catch (\Throwable) {
                $this->error('--from must be a date like 2026-09-11.');

                return self::INVALID;
            }
        }

        $this->showByMonth();

        $toMove = DB::table('drves')->where('conference_attendance', self::OLD)
            ->when(! $this->option('all'), fn ($q) => $q->where('created_at', '>=', $from));
        $count = (clone $toMove)->count();

        $this->newLine();
        $this->info(sprintf(
            '%d registration(s) %s would move from %s to %s.',
            $count,
            $this->option('all') ? '(all of them)' : 'created on or after ' . $from->toDateString(),
            self::OLD,
            Drf::CURRENT_CONFERENCE
        ));

        if (! $this->option('all')) {
            // Created before the date but changed after it: most likely a delegate of the
            // 9th conference who registered again and whose old record was overwritten.
            $review = DB::table('drves')->where('conference_attendance', self::OLD)
                ->where('created_at', '<', $from)->where('updated_at', '>=', $from)
                ->orderBy('id')
                ->get(['id', 'name', 'email', 'created_at', 'updated_at', 'payment_status', 'sponsor_id']);

            if ($review->isNotEmpty()) {
                $this->newLine();
                $this->warn("{$review->count()} registration(s) were created before {$from->toDateString()} but changed after it. "
                    . 'They are NOT moved; check them by hand (an old registration may have been overwritten, '
                    . 'and a "paid" status may be from the 9th conference):');
                $this->table(
                    ['ID', 'Name', 'Email', 'Created', 'Last changed', 'Payment', 'Sponsor ID'],
                    $review->map(fn ($r) => [$r->id, $r->name, $r->email, $r->created_at, $r->updated_at, $r->payment_status, $r->sponsor_id])->all()
                );
            }
        }

        if (! $this->option('apply')) {
            $this->newLine();
            $this->comment('Nothing changed. Run again with --apply to move them.');

            return self::SUCCESS;
        }

        if ($count === 0) {
            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Move {$count} registration(s) to " . Drf::CURRENT_CONFERENCE . '?')) {
            $this->comment('Cancelled.');

            return self::SUCCESS;
        }

        // Query builder, so updated_at stays as it was (it is what shows overwritten records).
        $moved = $toMove->update(['conference_attendance' => Drf::CURRENT_CONFERENCE]);
        $this->info("Moved {$moved} registration(s) to " . Drf::CURRENT_CONFERENCE . '.');

        return self::SUCCESS;
    }

    private function showByMonth(): void
    {
        $rows = DB::table('drves')->where('conference_attendance', self::OLD)->get(['created_at'])
            ->groupBy(fn ($r) => $r->created_at ? substr((string) $r->created_at, 0, 7) : 'no date')
            ->map->count()
            ->sortKeys();

        $this->newLine();
        $this->line('Registrations saved as ' . self::OLD . ', by month created:');
        $this->table(['Month', 'Registrations'], $rows->map(fn ($n, $month) => [$month, $n])->values()->all());
    }
}
