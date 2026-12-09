<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_applications', function (Blueprint $table): void {
            $table->uuid('affiliate_user_id')->primary();
            $table->foreign('affiliate_user_id')->references('user_id')->on('affiliate_accounts')->cascadeOnDelete();
            $table->uuid('version');
            $table->string('profile_type', 16);
            $table->string('company_name', 160)->nullable();
            $table->string('promotion_channel', 160)->nullable();
            $table->longText('identity_document')->nullable();
            $table->string('identity_extension', 4)->nullable();
            $table->longText('company_document')->nullable();
            $table->string('company_extension', 4)->nullable();
            $table->timestampTz('documents_expire_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_applications');
    }
};
