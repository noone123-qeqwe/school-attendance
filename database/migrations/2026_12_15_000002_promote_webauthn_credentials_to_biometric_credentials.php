<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('webauthn_credentials') && ! Schema::hasTable('biometric_credentials')) {
            Schema::rename('webauthn_credentials', 'biometric_credentials');
        }

        if (! Schema::hasTable('biometric_credentials')) {
            return;
        }

        Schema::table('biometric_credentials', function (Blueprint $table) {
            if (! Schema::hasColumn('biometric_credentials', 'device_identifier')) {
                $table->string('device_identifier', 64)->nullable()->after('credential_id');
            }
            if (! Schema::hasColumn('biometric_credentials', 'status')) {
                $table->string('status', 24)->default('active')->after('biometric_type');
            }
            if (! Schema::hasColumn('biometric_credentials', 'registered_at')) {
                $table->timestamp('registered_at')->nullable()->after('status');
            }
        });

        DB::table('biometric_credentials')
            ->select(['id', 'credential_id', 'revoked_at', 'created_at'])
            ->orderBy('id')
            ->chunkById(500, function ($credentials): void {
                foreach ($credentials as $credential) {
                    $normalizedId = rtrim(strtr(trim((string) $credential->credential_id), '+/', '-_'), '=');
                    DB::table('biometric_credentials')->where('id', $credential->id)->update([
                        'device_identifier' => hash('sha256', $normalizedId),
                        'status' => $credential->revoked_at === null ? 'active' : 'revoked',
                        'registered_at' => $credential->created_at ?? now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('biometric_credentials')) {
            return;
        }

        Schema::table('biometric_credentials', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['device_identifier', 'status', 'registered_at'],
                static fn (string $column): bool => Schema::hasColumn('biometric_credentials', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        if (! Schema::hasTable('webauthn_credentials')) {
            Schema::rename('biometric_credentials', 'webauthn_credentials');
        }
    }
};
