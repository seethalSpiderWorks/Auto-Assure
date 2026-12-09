<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-template switch for the report's "Category Scores" card (one bar per
 * rated section, under the Vehicle Summary) on the web report and the PDF.
 *
 * On for every template, so existing reports keep the card until it is
 * switched off on the template.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspection_types', function (Blueprint $table) {
            if (! Schema::hasColumn('inspection_types', 'show_category_scores')) {
                $table->boolean('show_category_scores')->default(true)->after('show_name_in_report');
            }
        });

        DB::table('inspection_types')->update(['show_category_scores' => true]);
    }

    public function down(): void
    {
        Schema::table('inspection_types', function (Blueprint $table) {
            if (Schema::hasColumn('inspection_types', 'show_category_scores')) {
                $table->dropColumn('show_category_scores');
            }
        });
    }
};
