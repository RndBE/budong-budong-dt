<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What was asked of the assistant, and what it answered.
 *
 * Every page here is server rendered, so a conversation held only in the
 * browser dies on the first menu click. It also means the history the model is
 * given comes from this table rather than from the request: a client cannot put
 * words in the assistant's mouth.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('conversation');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 12);
            $table->longText('content');
            // Steps, cards, sources and suggestions shown with an answer.
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'conversation', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_messages');
    }
};
