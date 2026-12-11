<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class ReEncrypt extends Command
{
    protected $signature = 'flowform:re-encrypt {--dry-run : Report what would change without writing}';

    protected $description = 'Re-encrypt stored secrets and encrypted submissions under the current APP_KEY (rotate keys via APP_PREVIOUS_KEYS)';

    /** @var list<array{0: string, 1: string, 2?: string}> table, column, optional boolean flag column */
    private const COLUMNS = [
        ['forms', 'captcha_secret'],
        ['forms', 'webhook_secret'],
        ['mail_settings', 'password'],
        ['mail_settings', 'api_key'],
        ['notification_channels', 'config'],
        ['webhook_subscriptions', 'secret'],
        ['submissions', 'data', 'is_encrypted'],
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $currentOnly = new Encrypter(Crypt::getKey(), (string) Config::get('app.cipher'));
        $changed = 0;
        $failed = [];

        // Query builder, not models: model accessors swallow decrypt failures and would write placeholders back.
        foreach (self::COLUMNS as $target) {
            [$table, $column] = $target;

            DB::table($table)
                ->whereNotNull($column)
                ->when(isset($target[2]), fn ($query) => $query->where($target[2], true))
                ->select(['id', $column])
                ->chunkById(200, function ($rows) use ($table, $column, $currentOnly, $dryRun, &$changed, &$failed): void {
                    foreach ($rows as $row) {
                        $ciphertext = (string) $row->{$column};

                        try {
                            $currentOnly->decryptString($ciphertext);

                            continue;
                        } catch (DecryptException) {
                        }

                        try {
                            $plaintext = Crypt::decryptString($ciphertext);
                        } catch (DecryptException) {
                            $failed[] = "{$table}.{$column} #{$row->id}";

                            continue;
                        }

                        if ($dryRun) {
                            $changed++;

                            continue;
                        }

                        // Matching the old ciphertext skips rows the app rewrote while this ran.
                        $changed += DB::table($table)
                            ->where('id', $row->id)
                            ->where($column, $ciphertext)
                            ->update([$column => $currentOnly->encryptString($plaintext)]);
                    }
                });
        }

        $this->info($dryRun ? "{$changed} values would be re-encrypted." : "Re-encrypted {$changed} values.");

        if (! $dryRun) {
            AuditLog::record('encryption.re_encrypted', details: ['re_encrypted' => $changed, 'undecryptable' => count($failed)]);
        }

        if ($failed !== []) {
            $this->error('No configured key (APP_KEY or APP_PREVIOUS_KEYS) can decrypt: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
