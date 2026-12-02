<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->string('customer_name');
            $table->string('phone')->nullable();
            $table->unsignedSmallInteger('people')->default(2);
            $table->dateTime('reserved_at');
            $table->unsignedBigInteger('table_id')->nullable();
            $table->string('status')->default('pending'); // pending, confirmed, seated, cancelled, no_show
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
