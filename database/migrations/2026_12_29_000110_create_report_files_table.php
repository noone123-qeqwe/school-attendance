<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Large PDF reports that are made in the background. Rows and files are removed after a day. */
    public function up(): void
    {
        if (Schema::hasTable('report_files')) {
            return;
        }

        Schema::create('report_files', function (Blueprint $table) {
            $table->id();
            // No foreign key: a removed account must leave the row, or its file would never be cleaned up.
            $table->unsignedBigInteger('user_id');
            $table->string('name', 160);
            $table->char('request_key', 40);
            $table->string('status', 12)->default('waiting');
            $table->unsignedInteger('rows')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'request_key']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_files');
    }
};
