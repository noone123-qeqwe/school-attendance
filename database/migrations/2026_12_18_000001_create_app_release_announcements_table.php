<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_release_announcements', function (Blueprint $table) {
            $table->string('release_id', 64)->primary();
            $table->string('version', 32);
            $table->unsignedInteger('recipient_count')->default(0);
            $table->timestamp('announced_at')->nullable();
            $table->timestamps();
        });

        // Record the release that introduced this feature as the baseline. Users
        // should only receive notices for later releases, not a false first alert.
        $versionData = json_decode((string) @file_get_contents(base_path('version.json')), true);
        $releaseId = is_array($versionData) ? ($versionData['release_id'] ?? $versionData['build'] ?? null) : null;
        $version = is_array($versionData) ? ($versionData['version'] ?? null) : null;
        if (is_string($releaseId) && trim($releaseId) !== '' && is_string($version) && trim($version) !== '') {
            DB::table('app_release_announcements')->insert([
                'release_id' => trim($releaseId),
                'version' => trim($version),
                'recipient_count' => 0,
                'announced_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_release_announcements');
    }
};
