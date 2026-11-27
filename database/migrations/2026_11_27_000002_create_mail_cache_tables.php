<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local cache of remote mailboxes. The remote store is the source of truth;
 * these rows exist so the message list renders instantly (Gmail-like).
 * Bodies are not stored: they are fetched on open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_account_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('name');
            $table->string('delimiter', 4)->default('/');
            $table->string('role', 16)->nullable(); // App\Webmail\Data\FolderRole
            $table->unsignedBigInteger('uid_validity')->default(0);
            $table->unsignedBigInteger('uid_next')->default(0);
            $table->unsignedBigInteger('last_synced_uid')->default(0);
            $table->unsignedInteger('total_count')->default(0);
            $table->unsignedInteger('unseen_count')->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['mail_account_id', 'path']);
        });

        Schema::create('mail_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mail_folder_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('uid');
            $table->string('message_id', 512)->nullable();     // without <>
            $table->string('in_reply_to', 512)->nullable();    // without <>
            $table->json('references')->nullable();            // list<string>, without <>
            $table->string('thread_key', 512);                  // conversation grouping key
            $table->string('subject', 998)->default('');
            $table->string('from_email', 320)->nullable();
            $table->string('from_name')->nullable();
            $table->json('to')->nullable();                    // list<{email,name}>
            $table->json('cc')->nullable();
            $table->timestamp('date')->nullable();
            $table->json('flags')->nullable();                 // raw IMAP flags
            $table->boolean('is_seen')->default(false);
            $table->boolean('is_flagged')->default(false);
            $table->boolean('is_answered')->default(false);
            $table->boolean('is_draft')->default(false);
            $table->boolean('has_attachments')->default(false);
            $table->unsignedInteger('size')->default(0);
            $table->string('snippet', 255)->nullable();
            $table->timestamps();

            $table->unique(['mail_folder_id', 'uid']);
            $table->index(['mail_folder_id', 'date']);
            $table->index(['mail_account_id', 'thread_key']);
            $table->index(['mail_account_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_messages');
        Schema::dropIfExists('mail_folders');
    }
};
