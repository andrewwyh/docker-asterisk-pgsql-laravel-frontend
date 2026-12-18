<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('sqlite');
        $schema->create('sip_trunks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->string('name');
            $t->string('mode');
            $t->string('host')->nullable();
            $t->integer('port');
            $t->string('username')->unique();
            $t->string('auth_username');
            $t->text('password');
            $t->boolean('enabled')->default(false);
            $t->string('caller_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'name']);
        });
        $schema->create('sip_grants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('trunk_id')->constrained('sip_trunks')->cascadeOnDelete();
            $t->foreignId('tenant_id')->constrained();
            $t->string('did')->nullable();
            $t->string('prefix')->nullable();
            $t->string('caller_id')->nullable();
            $t->unique(['trunk_id', 'tenant_id']);
            $t->unique(['trunk_id', 'did']);
        });
        $schema->create('sip_routes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('trunk_id')->constrained('sip_trunks')->cascadeOnDelete();
            $t->foreignId('tenant_id')->constrained();
            $t->string('direction');
            $t->string('digits');
            $t->string('destination')->nullable();
            $t->integer('strip')->default(0);
            $t->string('prepend')->nullable();
            $t->string('caller_id')->nullable();
            $t->string('overrides')->nullable();
            $t->unique(['trunk_id', 'direction', 'digits', 'tenant_id']);
        });
    }

    public function down(): void
    {
        foreach (['sip_routes', 'sip_grants', 'sip_trunks'] as $table) {
            Schema::connection('sqlite')->dropIfExists($table);
        }
    }
};
