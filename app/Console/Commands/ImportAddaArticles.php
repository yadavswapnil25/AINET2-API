<?php

namespace App\Console\Commands;

use App\Models\Blog;
use App\Services\Adda\WordPressImporter;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Same import as the "Import articles" button on the AINET Adda admin screen.
 *
 *   php artisan adda:import https://ppthakur.com/category/english-articles/
 */
class ImportAddaArticles extends Command
{
    protected $signature = 'adda:import
        {url : Address of a WordPress blog or category (or its /feed/)}
        {--status=published : Status for the new posts: published or draft}
        {--limit= : Import at most this many new articles}';

    protected $description = 'Copy articles (full text and images) from a WordPress blog into AINET Adda';

    public function handle(WordPressImporter $importer): int
    {
        $status = $this->option('status');
        if (! in_array($status, Blog::STATUSES, true)) {
            $this->error('--status must be published or draft.');

            return self::INVALID;
        }

        $limit = $this->option('limit');
        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->error('--limit must be a whole number of at least 1.');

            return self::INVALID;
        }

        $this->info('Reading ' . $this->argument('url') . ' ...');

        try {
            $report = $importer->import($this->argument('url'), $status, $limit !== null ? (int) $limit : null);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Feed: {$report['feed_url']} ({$report['found']} articles)");

        foreach ($report['imported'] as $row) {
            $this->line("  <info>imported</info> #{$row['id']} {$row['title']}");
        }
        foreach ($report['skipped'] as $row) {
            $this->line("  <comment>skipped</comment>  {$row['title']} ({$row['reason']})");
        }
        foreach ($report['failed'] as $row) {
            $this->line("  <error>failed</error>   {$row['title']}: {$row['reason']}");
        }

        $this->newLine();
        $this->info(sprintf(
            '%d imported, %d skipped, %d failed.',
            count($report['imported']),
            count($report['skipped']),
            count($report['failed'])
        ));

        return $report['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
