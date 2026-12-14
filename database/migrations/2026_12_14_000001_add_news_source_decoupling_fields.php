<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('articles')) {
            Schema::table('articles', function (Blueprint $table): void {
                if (! Schema::hasColumn('articles', 'content_purpose')) {
                    $table->string('content_purpose', 20)->default('website')->index()->after('review_status');
                }
                if (! Schema::hasColumn('articles', 'source_article_id')) {
                    $table->unsignedBigInteger('source_article_id')->nullable()->index()->after('content_purpose');
                }
                if (! Schema::hasColumn('articles', 'news_version')) {
                    $table->string('news_version', 30)->nullable()->after('source_article_id');
                }
            });

            if (Schema::hasTable('categories') && Schema::hasColumn('categories', 'slug')) {
                DB::table('articles')
                    ->whereIn('category_id', DB::table('categories')->select('id')->where('slug', 'news-source'))
                    ->update(['content_purpose' => 'news_source']);
            }
        }

        if (Schema::hasTable('manual_publications')) {
            Schema::table('manual_publications', function (Blueprint $table): void {
                if (! Schema::hasColumn('manual_publications', 'news_version')) {
                    $table->string('news_version', 30)->nullable()->after('article_id');
                }
                if (! Schema::hasColumn('manual_publications', 'preflight_snapshot')) {
                    $table->json('preflight_snapshot')->nullable()->after('source_snapshot');
                }
                if (! Schema::hasColumn('manual_publications', 'rejection_reason_code')) {
                    $table->string('rejection_reason_code', 40)->nullable()->index()->after('result_note');
                }
                if (! Schema::hasColumn('manual_publications', 'rejection_note')) {
                    $table->text('rejection_note')->nullable()->after('rejection_reason_code');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('manual_publications')) {
            Schema::table('manual_publications', function (Blueprint $table): void {
                if (Schema::hasColumn('manual_publications', 'rejection_reason_code')) {
                    $table->dropIndex(['rejection_reason_code']);
                }
                $columns = array_values(array_filter([
                    Schema::hasColumn('manual_publications', 'news_version') ? 'news_version' : null,
                    Schema::hasColumn('manual_publications', 'preflight_snapshot') ? 'preflight_snapshot' : null,
                    Schema::hasColumn('manual_publications', 'rejection_reason_code') ? 'rejection_reason_code' : null,
                    Schema::hasColumn('manual_publications', 'rejection_note') ? 'rejection_note' : null,
                ]));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('articles')) {
            Schema::table('articles', function (Blueprint $table): void {
                if (Schema::hasColumn('articles', 'content_purpose')) {
                    $table->dropIndex(['content_purpose']);
                }
                if (Schema::hasColumn('articles', 'source_article_id')) {
                    $table->dropIndex(['source_article_id']);
                }
                $columns = array_values(array_filter([
                    Schema::hasColumn('articles', 'content_purpose') ? 'content_purpose' : null,
                    Schema::hasColumn('articles', 'source_article_id') ? 'source_article_id' : null,
                    Schema::hasColumn('articles', 'news_version') ? 'news_version' : null,
                ]));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
