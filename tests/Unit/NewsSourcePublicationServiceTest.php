<?php

namespace Tests\Unit;

use App\Models\Article;
use App\Services\GeoFlow\NewsSourcePublicationService;
use Tests\TestCase;

class NewsSourcePublicationServiceTest extends TestCase
{
    public function test_news_source_snapshot_becomes_stale_after_content_changes(): void
    {
        $article = new Article([
            'title' => '原始标题',
            'content' => '原始正文',
            'excerpt' => '摘要',
            'keywords' => '关键词',
            'meta_description' => '描述',
            'content_purpose' => Article::CONTENT_PURPOSE_NEWS_SOURCE,
            'news_version' => 'v1',
        ]);
        $article->id = 166;
        $service = app(NewsSourcePublicationService::class);
        $snapshot = $service->snapshot($article, ['status' => 'clean', 'match_count' => 0]);

        $this->assertTrue($service->snapshotIsFresh($article, $snapshot));

        $article->title = '修改后的标题';

        $this->assertFalse($service->snapshotIsFresh($article, $snapshot));
    }

    public function test_website_articles_are_not_news_source_articles(): void
    {
        $article = new Article(['content_purpose' => Article::CONTENT_PURPOSE_WEBSITE]);

        $this->assertFalse($article->isNewsSource());
    }
}
