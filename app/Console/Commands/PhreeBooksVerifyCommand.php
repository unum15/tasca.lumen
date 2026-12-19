<?php

namespace App\Console\Commands;

use App\Accounting\PhreeBooksVerifier;
use Illuminate\Console\Command;

class PhreeBooksVerifyCommand extends Command
{
    protected $signature = 'phreebooks:verify
        {--differences= : Where to write the differences (CSV); default storage/app/phreebooks/verify-differences.csv}
        {--show=10 : How many differences to print per check}';

    protected $description = 'Compare the imported books with PhreeBooks.';

    public function handle()
    {
        $results = (new PhreeBooksVerifier('phreebooks_import'))->run();
        $rows = [];
        $total = 0;
        $totalExplained = 0;
        foreach ($results as $check => $result) {
            $count = count($result['differences']);
            $explained = count($result['explained']);
            $total += $count;
            $totalExplained += $explained;
            $this->line(sprintf('%s %s: %d compared, %d different%s',
                $count ? '<error>DIFF</error>' : '<info>OK  </info>', $check, $result['compared'], $count,
                $explained ? ", $explained explained" : ''));
            foreach (array_slice($result['differences'], 0, (int) $this->option('show')) as $d) {
                $this->line("       {$d[0]}: PhreeBooks {$d[1]}, Tasca {$d[2]}");
            }
            if ($count > (int) $this->option('show')) {
                $this->line('       ...');
            }
            foreach ($result['differences'] as $d) {
                $rows[] = array_merge([$check], $d, ['']);
            }
            foreach ($result['explained'] as $d) {
                $rows[] = array_merge([$check], $d);
            }
        }
        $file = $this->option('differences') ?: storage_path('app/phreebooks/verify-differences.csv');
        PhreeBooksImportCommand::writeCsv($file, ['check', 'what', 'phreebooks', 'tasca', 'explained by'], $rows);
        $this->info("$total unexplained differences and $totalExplained explained ones, listed in $file");
        return $total ? 1 : 0;
    }
}
