<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->string('name');
            $table->string('area')->default('Salón');
            $table->unsignedSmallInteger('seats')->default(4);
            $table->string('status')->default('free'); // free, occupied, reserved
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_tables');
    }
};
