<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Sign in with Divers Hub" on Topside booking pages
 * (docs/app-api/TOPSIDE-SIGNIN.md). Three new tables on the users database.
 * Nothing existing is changed: the redesign slot shares the one production
 * database, so this only adds. Safe to run twice.
 *
 * Every row carries `client` ('topside-test' on the slot, 'topside' on
 * production), so the slot's rows can be told apart and deleted in one
 * query: DELETE FROM <table> WHERE client = 'topside-test'.
 *
 * - topside_signin_codes: one-time codes, 60 seconds, only the SHA-256 of
 *   the code is kept.
 * - topside_diver_refs: the random id each operator knows a diver by, and
 *   the boxes the diver ticked last time for that operator.
 * - topside_shares: what the diver shared, with whom, and when. Written
 *   when Topside collects the code, not when the diver presses "Share".
 *
 * The deploy workflow does not run migrations; run this by hand after
 * deploying, as for the others.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('topside_signin_codes')) {
            Schema::create('topside_signin_codes', function (Blueprint $table) {
                $table->id();
                $table->char('code_hash', 64)->unique();
                $table->unsignedBigInteger('user_id');
                $table->string('client', 20);
                $table->char('operator_ref', 36);
                $table->unsignedBigInteger('hub_operator_id')->nullable();
                $table->string('operator_name', 120);
                $table->char('challenge', 43);
                $table->json('fields');
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('topside_diver_refs')) {
            Schema::create('topside_diver_refs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('client', 20);
                $table->char('operator_ref', 36);
                $table->char('ref', 32)->unique();
                $table->json('last_fields')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'client', 'operator_ref']);
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('topside_shares')) {
            Schema::create('topside_shares', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('client', 20);
                $table->char('operator_ref', 36);
                $table->string('operator_name', 120);
                $table->json('fields');
                $table->timestamp('shared_at')->nullable();

                $table->index(['user_id', 'shared_at']);
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('topside_shares');
        Schema::dropIfExists('topside_diver_refs');
        Schema::dropIfExists('topside_signin_codes');
    }
};
