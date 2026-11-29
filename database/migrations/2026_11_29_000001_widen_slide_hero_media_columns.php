<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('slide_heroes')) {
            Schema::table('slide_heroes', function (Blueprint $table) {
                $table->text('image1')->nullable()->change();
                $table->text('image2')->nullable()->change();
                $table->text('image3')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('slide_heroes')) {
            Schema::table('slide_heroes', function (Blueprint $table) {
                $table->string('image1')->nullable()->change();
                $table->string('image2')->nullable()->change();
                $table->string('image3')->nullable()->change();
            });
        }
    }
};
