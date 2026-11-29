<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('campaign_emails', function (Blueprint $table) {
            $table->id();
            $table->uuid('concert_id')->index();
            $table->uuid('customer_id');
            $table->string('recipient');
            $table->string('subject');
            $table->text('body');
            $table->timestampTz('sent_at')->useCurrent();
            $table->unique(['concert_id', 'customer_id']);
        });
        Schema::create('concert_campaigns', function (Blueprint $table) {
            $table->uuid('concert_id')->primary();
            $table->integer('recipients');
            $table->integer('sent');
            $table->timestampTz('finished_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('concert_campaigns');
        Schema::dropIfExists('campaign_emails');
    }
};
