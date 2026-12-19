<?php

namespace App\Console\Commands;

use App\Accounting\PhreeBooksImporter;
use Illuminate\Console\Command;

class PhreeBooksImportCommand extends Command
{
    protected $signature = 'phreebooks:import
        {--force : Import even though the accounting tables hold records entered in Tasca (they are deleted)}
        {--exceptions= : Where to write the exceptions (CSV); default storage/app/phreebooks/import-exceptions.csv}';

    protected $description = 'Replace the accounting tables with a copy of the PhreeBooks books.';

    public function handle()
    {
        $importer = new PhreeBooksImporter('phreebooks_import', function ($text) {
            $this->line("  $text");
        });
        $started = microtime(true);
        try {
            $counts = $importer->run((bool) $this->option('force'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $this->info(sprintf('Imported in %.0f s:', microtime(true) - $started));
        foreach ($counts as $table => $count) {
            $this->line(sprintf('  %-26s %8d', $table, $count));
        }

        $exceptions = $importer->exceptions();
        $file = $this->option('exceptions') ?: storage_path('app/phreebooks/import-exceptions.csv');
        self::writeCsv($file, ['category', 'phreebooks', 'detail'], $exceptions);
        $byCategory = [];
        foreach ($exceptions as $e) {
            $byCategory[$e[0]] = ($byCategory[$e[0]] ?? 0) + 1;
        }
        ksort($byCategory);
        $this->info(count($exceptions) . " exceptions, listed in $file" . ($byCategory ? ':' : ''));
        foreach ($byCategory as $category => $count) {
            $this->line(sprintf('  %-30s %6d', $category, $count));
        }
        return 0;
    }

    public static function writeCsv(string $file, array $header, array $rows): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0770, true);
        }
        $out = fopen($file, 'w');
        fputcsv($out, $header);
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        fclose($out);
    }
}
