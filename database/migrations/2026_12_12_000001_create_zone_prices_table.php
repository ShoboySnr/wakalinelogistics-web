<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zone_prices', function (Blueprint $table) {
            $table->id();
            $table->string('pickup_zone');
            $table->string('delivery_zone');
            $table->decimal('price', 12, 2);
            $table->timestamps();
            $table->unique(['pickup_zone', 'delivery_zone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zone_prices');
    }
};
