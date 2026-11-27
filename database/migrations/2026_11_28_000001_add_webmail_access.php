<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webmail access for Nebulio mailboxes: the admin grants it per mailbox
 * (off by default) and the mailbox owner signs in with the mailbox password.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mailboxes', function (Blueprint $table) {
            $table->boolean('webmail_access')->default(false)->after('can_receive');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('mailbox_id')->nullable()->unique()->after('is_active')
                ->constrained('mailboxes')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mailbox_id');
        });

        Schema::table('mailboxes', function (Blueprint $table) {
            $table->dropColumn('webmail_access');
        });
    }
};
