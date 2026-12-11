<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getColumnType('forms', 'webhook_secret') !== 'text') {
            Schema::table('forms', function (Blueprint $table): void {
                $table->text('webhook_secret')->nullable()->change();
            });
        }

        $this->updateSecrets(function (string $value): ?string {
            try {
                Crypt::decryptString($value);

                return null;
            } catch (DecryptException) {
                return Crypt::encryptString($value);
            }
        });
    }

    public function down(): void
    {
        $this->updateSecrets(fn (string $value): ?string => Encrypter::appearsEncrypted($value)
            ? Crypt::decryptString($value)
            : null);
    }

    private function updateSecrets(Closure $convert): void
    {
        $forms = DB::table('forms')->select('id', 'webhook_secret')->whereNotNull('webhook_secret');

        foreach ($forms->lazyById(200) as $form) {
            $value = $convert($form->webhook_secret);
            if ($value === null) {
                continue;
            }

            DB::table('forms')->where('id', $form->id)
                ->where('webhook_secret', $form->webhook_secret)
                ->update(['webhook_secret' => $value]);
        }
    }
};
