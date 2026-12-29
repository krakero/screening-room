<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->text('biography')->nullable()->after('profile_path');
            $table->date('birthday')->nullable()->after('biography');
            $table->date('deathday')->nullable()->after('birthday');
            $table->string('place_of_birth')->nullable()->after('deathday');
            $table->json('filmography')->nullable()->after('place_of_birth');
            $table->timestamp('details_synced_at')->nullable()->after('filmography');
        });
    }

    public function down(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->dropColumn(['biography', 'birthday', 'deathday', 'place_of_birth', 'filmography', 'details_synced_at']);
        });
    }
};
