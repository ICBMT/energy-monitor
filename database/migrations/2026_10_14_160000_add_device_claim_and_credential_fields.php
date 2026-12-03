<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const CLAIM_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function up(): void
    {
        // Encrypted ciphertext exceeds VARCHAR(255); uniqueness moves to device_token_hash.
        // Steps are idempotent so a previously failed partial run can complete.
        $this->ensureDeviceTokenIsText();
        $this->ensureClaimColumns();
        $this->ensureSiteAndNameNullable();
        $this->backfillCredentials();
        $this->finalizeConstraints();
        $this->ensureCredentialAuditsTable();
    }

    public function down(): void
    {
        Schema::dropIfExists('device_credential_audits');

        foreach (DB::table('devices')->orderBy('id')->get() as $row) {
            try {
                $plain = Crypt::decryptString($row->device_token);
            } catch (Throwable) {
                $plain = Str::password(40, symbols: false);
            }

            DB::table('devices')->where('id', $row->id)->update([
                'device_token' => $plain,
            ]);
        }

        Schema::table('devices', function (Blueprint $table) {
            if (Schema::hasColumn('devices', 'claimed_by_user_id')) {
                $table->dropConstrainedForeignId('claimed_by_user_id');
            }
            if (Schema::hasColumn('devices', 'company_id')) {
                $table->dropConstrainedForeignId('company_id');
            }
        });

        $this->dropIndexIfExists('devices', 'devices_claim_code_hash_unique');
        $this->dropIndexIfExists('devices', 'devices_device_token_hash_unique');
        $this->dropIndexIfExists('devices', 'devices_previous_device_token_hash_index');
        $this->dropIndexIfExists('devices', 'devices_company_id_claimed_at_index');

        Schema::table('devices', function (Blueprint $table) {
            $drop = array_values(array_filter([
                Schema::hasColumn('devices', 'claim_code_hash') ? 'claim_code_hash' : null,
                Schema::hasColumn('devices', 'claim_code_encrypted') ? 'claim_code_encrypted' : null,
                Schema::hasColumn('devices', 'device_token_hash') ? 'device_token_hash' : null,
                Schema::hasColumn('devices', 'previous_device_token_hash') ? 'previous_device_token_hash' : null,
                Schema::hasColumn('devices', 'previous_device_token_encrypted') ? 'previous_device_token_encrypted' : null,
                Schema::hasColumn('devices', 'previous_token_expires_at') ? 'previous_token_expires_at' : null,
                Schema::hasColumn('devices', 'rotation_id') ? 'rotation_id' : null,
                Schema::hasColumn('devices', 'token_delivered_at') ? 'token_delivered_at' : null,
                Schema::hasColumn('devices', 'token_rotated_at') ? 'token_rotated_at' : null,
                Schema::hasColumn('devices', 'claimed_at') ? 'claimed_at' : null,
                Schema::hasColumn('devices', 'released_at') ? 'released_at' : null,
                Schema::hasColumn('devices', 'is_released') ? 'is_released' : null,
            ]));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });

        DB::table('devices')->whereNull('site_id')->delete();
        DB::table('devices')->whereNull('name')->update(['name' => 'Device']);

        Schema::table('devices', function (Blueprint $table) {
            $table->dropForeign(['site_id']);
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->string('device_token')->nullable(false)->change();
            $table->unsignedBigInteger('site_id')->nullable(false)->change();
            $table->string('name')->nullable(false)->change();
            $table->unique('device_token');
            $table->foreign('site_id')->references('id')->on('sites')->cascadeOnDelete();
        });
    }

    private function ensureDeviceTokenIsText(): void
    {
        $this->dropIndexIfExists('devices', 'devices_device_token_unique');

        $type = strtolower((string) Schema::getColumnType('devices', 'device_token'));

        if (! in_array($type, ['text', 'longtext', 'mediumtext'], true)) {
            Schema::table('devices', function (Blueprint $table) {
                $table->text('device_token')->change();
            });
        }
    }

    private function ensureClaimColumns(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            if (! Schema::hasColumn('devices', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained()->nullOnDelete();
            }
            if (! Schema::hasColumn('devices', 'claim_code_hash')) {
                $table->string('claim_code_hash', 64)->nullable()->after('device_uuid');
            }
            if (! Schema::hasColumn('devices', 'claim_code_encrypted')) {
                $table->text('claim_code_encrypted')->nullable()->after('claim_code_hash');
            }
            if (! Schema::hasColumn('devices', 'device_token_hash')) {
                $table->string('device_token_hash', 64)->nullable()->after('device_token');
            }
            if (! Schema::hasColumn('devices', 'previous_device_token_hash')) {
                $table->string('previous_device_token_hash', 64)->nullable()->after('device_token_hash');
            }
            if (! Schema::hasColumn('devices', 'previous_device_token_encrypted')) {
                $table->text('previous_device_token_encrypted')->nullable()->after('previous_device_token_hash');
            }
            if (! Schema::hasColumn('devices', 'previous_token_expires_at')) {
                $table->timestamp('previous_token_expires_at')->nullable()->after('previous_device_token_encrypted');
            }
            if (! Schema::hasColumn('devices', 'rotation_id')) {
                $table->uuid('rotation_id')->nullable()->after('previous_token_expires_at');
            }
            if (! Schema::hasColumn('devices', 'token_delivered_at')) {
                $table->timestamp('token_delivered_at')->nullable()->after('rotation_id');
            }
            if (! Schema::hasColumn('devices', 'token_rotated_at')) {
                $table->timestamp('token_rotated_at')->nullable()->after('token_delivered_at');
            }
            if (! Schema::hasColumn('devices', 'claimed_at')) {
                $table->timestamp('claimed_at')->nullable()->after('token_rotated_at');
            }
            if (! Schema::hasColumn('devices', 'released_at')) {
                $table->timestamp('released_at')->nullable()->after('claimed_at');
            }
            if (! Schema::hasColumn('devices', 'claimed_by_user_id')) {
                $table->foreignId('claimed_by_user_id')->nullable()->after('released_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('devices', 'is_released')) {
                $table->boolean('is_released')->default(false)->after('claimed_by_user_id');
            }
        });
    }

    private function ensureSiteAndNameNullable(): void
    {
        try {
            Schema::table('devices', function (Blueprint $table) {
                $table->dropForeign(['site_id']);
            });
        } catch (Throwable) {
            // Foreign key may already have been dropped on a partial run.
        }

        Schema::table('devices', function (Blueprint $table) {
            $table->unsignedBigInteger('site_id')->nullable()->change();
            $table->string('name')->nullable()->change();
        });

        try {
            Schema::table('devices', function (Blueprint $table) {
                $table->foreign('site_id')->references('id')->on('sites')->nullOnDelete();
            });
        } catch (Throwable) {
            // Foreign key may already exist.
        }
    }

    private function backfillCredentials(): void
    {
        $sites = DB::table('sites')->pluck('company_id', 'id');

        foreach (DB::table('devices')->orderBy('id')->get() as $row) {
            $needsTokenHash = ! is_string($row->device_token_hash ?? null) || $row->device_token_hash === '';
            $needsClaim = ! is_string($row->claim_code_hash ?? null) || $row->claim_code_hash === '';

            if (! $needsTokenHash && ! $needsClaim) {
                continue;
            }

            $updates = [
                'company_id' => $row->company_id ?? ($row->site_id ? ($sites[$row->site_id] ?? null) : null),
                'is_released' => (bool) ($row->is_released ?? false),
            ];

            if ($needsClaim) {
                $claimCode = $this->generateClaimCode();
                $updates['claim_code_hash'] = hash('sha256', $claimCode);
                $updates['claim_code_encrypted'] = Crypt::encryptString($claimCode);
            }

            if ($needsTokenHash) {
                $plainToken = $this->resolvePlainToken((string) ($row->device_token ?? ''));
                $updates['device_token_hash'] = hash('sha256', $plainToken);
                $updates['device_token'] = Crypt::encryptString($plainToken);
                $updates['token_delivered_at'] = $row->token_delivered_at ?? ($row->site_id ? now() : null);
                $updates['claimed_at'] = $row->claimed_at ?? ($row->site_id ? ($row->created_at ?? now()) : null);
            }

            DB::table('devices')->where('id', $row->id)->update($updates);
        }
    }

    private function finalizeConstraints(): void
    {
        // Ensure required columns are non-null before uniqueness.
        DB::statement('UPDATE devices SET is_released = 0 WHERE is_released IS NULL');

        Schema::table('devices', function (Blueprint $table) {
            $table->string('claim_code_hash', 64)->nullable(false)->change();
            $table->text('claim_code_encrypted')->nullable(false)->change();
            $table->string('device_token_hash', 64)->nullable(false)->change();
        });

        if (! $this->indexExists('devices', 'devices_claim_code_hash_unique')) {
            Schema::table('devices', function (Blueprint $table) {
                $table->unique('claim_code_hash');
            });
        }

        if (! $this->indexExists('devices', 'devices_device_token_hash_unique')) {
            Schema::table('devices', function (Blueprint $table) {
                $table->unique('device_token_hash');
            });
        }

        if (! $this->indexExists('devices', 'devices_previous_device_token_hash_index')) {
            Schema::table('devices', function (Blueprint $table) {
                $table->index(['previous_device_token_hash']);
            });
        }

        if (! $this->indexExists('devices', 'devices_company_id_claimed_at_index')) {
            Schema::table('devices', function (Blueprint $table) {
                $table->index(['company_id', 'claimed_at']);
            });
        }
    }

    private function ensureCredentialAuditsTable(): void
    {
        if (Schema::hasTable('device_credential_audits')) {
            return;
        }

        Schema::create('device_credential_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->string('ip_address', 45)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['device_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    private function resolvePlainToken(string $stored): string
    {
        if ($stored === '') {
            return Str::password(40, symbols: false);
        }

        // Already encrypted ciphertext from a partial/previous run.
        if (str_starts_with($stored, 'eyJ')) {
            try {
                return Crypt::decryptString($stored);
            } catch (Throwable) {
                return Str::password(40, symbols: false);
            }
        }

        return $stored;
    }

    private function indexExists(string $table, string $indexName): bool
    {
        return Schema::hasIndex($table, $indexName);
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        if (! $this->indexExists($table, $indexName)) {
            // Also try the short Laravel name without table prefix for SQLite.
            $short = str_starts_with($indexName, $table.'_')
                ? substr($indexName, strlen($table) + 1)
                : $indexName;

            if ($short === $indexName || ! Schema::hasIndex($table, $short)) {
                // Fall back to dropping by column list used by the original schema.
                if ($indexName === 'devices_device_token_unique' && Schema::hasIndex($table, ['device_token'])) {
                    Schema::table($table, function (Blueprint $blueprint) {
                        $blueprint->dropUnique(['device_token']);
                    });
                }

                return;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($short) {
                $blueprint->dropIndex($short);
            });

            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($indexName) {
            $blueprint->dropIndex($indexName);
        });
    }

    private function generateClaimCode(): string
    {
        $code = '';
        $max = strlen(self::CLAIM_ALPHABET) - 1;

        for ($i = 0; $i < 10; $i++) {
            $code .= self::CLAIM_ALPHABET[random_int(0, $max)];
        }

        return $code;
    }
};
