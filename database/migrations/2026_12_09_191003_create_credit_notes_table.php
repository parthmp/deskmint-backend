<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('credit_notes', function (Blueprint $table) {

            $table->id();

			$table->unsignedBigInteger('invoice_id');
			$table->foreign('invoice_id')->references('id')->on('invoices')->onDelete('cascade');

			$table->string('credit_note_number', 255);

			$table->unsignedBigInteger('currency_id');
			$table->foreign('currency_id')->references('id')->on('currencies')->onDelete('cascade');

			$table->decimal('amount', 10, 2);

			$table->string('pdf', 255)->default('');
			$table->string('xml', 255)->default('');

            $table->timestamps();

        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_notes');
    }
};
