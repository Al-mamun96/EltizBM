<?php

namespace App\Console\Commands;

use App\Models\AiKnowledgeSheet;
use App\Models\Business;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AiSheetImport extends Command
{
    protected $signature = 'ai-sheet:import {path=database/data/ai-reply-sheet.json} {--business= : Business id (default: first business)} {--source=import}';

    protected $description = 'Import a new versioned AI reply knowledge sheet from JSON and activate it';

    public function handle(): int
    {
        $path = $this->argument('path');
        $full = str_starts_with($path, '/') ? $path : base_path($path);
        if (! is_file($full)) {
            $this->error('Sheet file not found: '.$full);

            return self::FAILURE;
        }
        $payload = json_decode((string) file_get_contents($full), true);
        if (! is_array($payload) || empty($payload['products']) || ! is_array($payload['products'])) {
            $this->error('Sheet JSON must contain a non-empty products array.');

            return self::FAILURE;
        }
        $business = $this->option('business')
            ? Business::find((int) $this->option('business'))
            : Business::orderBy('id')->first();
        if (! $business) {
            $this->error('Business not found.');

            return self::FAILURE;
        }

        $sheet = DB::transaction(function () use ($business, $payload) {
            DB::table('businesses')->where('id', $business->id)->lockForUpdate()->first();
            $version = (int) AiKnowledgeSheet::where('business_id', $business->id)->max('version') + 1;
            AiKnowledgeSheet::where('business_id', $business->id)->update(['active' => false]);

            return AiKnowledgeSheet::create([
                'business_id' => $business->id,
                'version' => $version,
                'source' => (string) $this->option('source'),
                'payload' => $payload,
                'active' => true,
            ]);
        });

        $this->info('AI sheet v'.$sheet->version.' active for business '.$business->id
            .' ('.count($payload['products']).' products).');

        return self::SUCCESS;
    }
}
