<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pending_khqr_payments')) {
            return;
        }

        Schema::create('pending_khqr_payments', function (Blueprint $table) {
            $table->id();
            $table->string('md5', 32)->unique();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->longText('payload');
            $table->decimal('expected_total', 12, 2);
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('bakong_ref')->nullable();
            $table->text('fail_reason')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_khqr_payments');
    }
};
