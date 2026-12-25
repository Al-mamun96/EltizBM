<?php

namespace App\Console\Commands;

use App\Models\AiConversationMemory;
use Illuminate\Console\Command;

class AiSheetLearn extends Command
{
    protected $signature = 'ai-sheet:learn {--business= : Business id} {--limit=50}';

    protected $description = 'List human corrections as proposed sheet alias/FAQ updates (owner approves, nothing auto-applied)';

    public function handle(): int
    {
        $query = AiConversationMemory::whereNotNull('human_correction')->orderByDesc('id')
            ->limit((int) $this->option('limit'));
        if ($this->option('business')) {
            $query->where('business_id', (int) $this->option('business'));
        }
        $rows = $query->get();
        if ($rows->isEmpty()) {
            $this->info('No human corrections recorded yet.');

            return self::SUCCESS;
        }
        foreach ($rows as $row) {
            $this->line('#'.$row->id.' intent='.($row->intent ?? '-')
                .' product='.($row->matched_product ?? '-')
                .' customer="'.mb_substr((string) $row->text, 0, 120).'"'
                .' correction="'.mb_substr((string) $row->human_correction, 0, 200).'"');
        }
        $this->info('Review these, add approved aliases/FAQ to the sheet JSON, then run ai-sheet:import.');

        return self::SUCCESS;
    }
}
