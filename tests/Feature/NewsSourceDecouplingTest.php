<?php

namespace Tests\Feature;

use App\Exceptions\ArticleRiskGateException;
use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\SensitiveWord;
use App\Services\GeoFlow\ArticleRiskScanner;
use App\Services\GeoFlow\ArticleWorkflowTransitionService;
use App\Services\GeoFlow\NewsSourcePublicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NewsSourceDecouplingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_news_source_is_hidden_from_public_pages_sitemaps_and_api_when_flag_is_on_or_off(): void
    {
        $newsSource = $this->article([
            'title' => 'news-source-isolation-marker',
            'slug' => 'news-source-isolation-marker',
            'content_purpose' => Article::CONTENT_PURPOSE_NEWS_SOURCE,
            'status' => 'published',
            'review_status' => 'approved',
        ]);
        $websiteArticle = $this->article([
            'title' => 'website-remains-public-marker',
            'slug' => 'website-remains-public-marker',
            'status' => 'published',
            'review_status' => 'approved',
        ]);
        $token = $this->admin()->createToken('news-source-read', ['articles:read'])->plainTextToken;

        foreach ([true, false] as $enabled) {
            config()->set('geoflow.news_source_decoupling_enabled', $enabled);

            $this->get('/?search=news-source-isolation-marker')
                ->assertOk()
                ->assertDontSee('news-source-isolation-marker');
            $this->get('/article/'.$newsSource->slug)->assertNotFound();
            $this->get('/article/'.$websiteArticle->slug)->assertOk()->assertSee($websiteArticle->title);

            $this->get('/sitemap.xml')->assertOk()->assertDontSee($newsSource->slug);
            $this->get('/sitemap.txt')->assertOk()->assertDontSee($newsSource->slug);

            $this->withToken($token)
                ->getJson('/api/v1/articles')
                ->assertOk()
                ->assertDontSee('news-source-isolation-marker')
                ->assertSee('website-remains-public-marker');
            $this->withToken($token)
                ->getJson('/api/v1/articles/'.$newsSource->id)
                ->assertNotFound();
        }
    }

    public function test_warning_risk_requires_manual_approval_and_recorded_release_confirmation(): void
    {
        $article = $this->article([
            'content_purpose' => Article::CONTENT_PURPOSE_NEWS_SOURCE,
            'review_status' => 'auto_approved',
        ]);
        SensitiveWord::query()->create([
            'word' => '需人工确认',
            'severity' => 'warning',
            'category' => 'claim',
        ]);
        $scanner = app(ArticleRiskScanner::class);
        $scanner->clearRuleCache();
        $scan = $scanner->record($article, 'test');
        $service = app(NewsSourcePublicationService::class);

        $this->assertSame('warning', $scan->status);
        $autoApproved = $service->eligibility($article->fresh());
        $this->assertFalse($autoApproved['eligible']);
        $this->assertContains('risk_release_confirmation_required', $autoApproved['reasons']);

        $admin = $this->admin();
        $article->update(['review_status' => 'approved']);
        try {
            app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'approve', $admin->id);
            $this->fail('A warning scan must not be approved without a risk release reason.');
        } catch (ArticleRiskGateException) {
            $this->assertSame('approved', $article->fresh()->review_status);
        }
        app(ArticleWorkflowTransitionService::class)->humanAction(
            $article->fresh(),
            'approve',
            $admin->id,
            riskOverrideReason: '人工复核并确认风险。',
        );

        $manualApproved = $service->eligibility($article->fresh());
        $this->assertTrue($manualApproved['eligible']);
        $this->assertSame('warning', $manualApproved['risk_status']);
    }

    public function test_clean_zero_hit_scan_allows_auto_approved_news_source(): void
    {
        $article = $this->article([
            'content_purpose' => Article::CONTENT_PURPOSE_NEWS_SOURCE,
            'review_status' => 'auto_approved',
        ]);
        app(ArticleRiskScanner::class)->record($article, 'test');

        $eligibility = app(NewsSourcePublicationService::class)->eligibility($article->fresh());

        $this->assertTrue($eligibility['eligible']);
        $this->assertSame('clean', $eligibility['risk_status']);
    }

    public function test_news_source_eligibility_surfaces_traditional_character_findings(): void
    {
        $article = $this->article([
            'content' => '資料顯示市場發展。',
            'content_purpose' => Article::CONTENT_PURPOSE_NEWS_SOURCE,
            'review_status' => 'approved',
        ]);
        app(ArticleRiskScanner::class)->record($article, 'test');

        $eligibility = app(NewsSourcePublicationService::class)->eligibility($article->fresh());

        $this->assertFalse($eligibility['eligible']);
        $this->assertContains('non_simplified_chinese', $eligibility['reasons']);
        $this->assertSame('content', $eligibility['risk_findings'][0]['field']);
        $this->assertStringContainsString('發', $eligibility['risk_findings'][0]['word']);
    }

    public function test_editing_any_news_source_content_field_advances_version_and_resets_review(): void
    {
        $article = $this->article([
            'content_purpose' => Article::CONTENT_PURPOSE_NEWS_SOURCE,
            'news_version' => 'v1',
            'review_status' => 'approved',
        ]);

        foreach ([
            'title' => '更新标题',
            'excerpt' => '更新摘要',
            'content' => '更新正文',
            'keywords' => '更新关键词',
            'meta_description' => '更新描述',
        ] as $field => $value) {
            $version = $article->news_version;
            $article->update([$field => $value]);

            $this->assertSame(Article::CONTENT_PURPOSE_NEWS_SOURCE, $article->fresh()->content_purpose);
            $this->assertSame('pending', $article->fresh()->review_status);
            $this->assertSame('v'.((int) substr((string) $version, 1) + 1), $article->fresh()->news_version);
            DB::table('articles')->where('id', $article->id)->update(['review_status' => 'approved']);
            $article->refresh();
        }
    }

    public function test_traditional_chinese_news_source_cannot_be_approved_until_converted(): void
    {
        $article = $this->article([
            'title' => '臺灣產業觀察',
            'content' => '內容資料顯示市場發展快速。',
            'content_purpose' => Article::CONTENT_PURPOSE_NEWS_SOURCE,
            'news_version' => 'v1',
        ]);
        $scanner = app(ArticleRiskScanner::class);
        $scan = $scanner->record($article, 'test');

        $this->assertSame('blocked', $scan->status);
        $this->assertContains(
            'non_simplified_chinese',
            array_column($scan->matches, 'category'),
        );

        try {
            app(ArticleWorkflowTransitionService::class)->humanAction($article, 'approve');
            $this->fail('Traditional Chinese news-source content must not be approved.');
        } catch (ArticleRiskGateException $exception) {
            $this->assertSame('blocked', $exception->riskStatus);
            $this->assertSame('pending', $article->fresh()->review_status);
        }

        $article->update([
            'title' => '台湾产业观察',
            'content' => '内容资料显示市场发展快速。',
        ]);
        $scanner->record($article->fresh(), 'test');

        $approved = app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'approve');
        $this->assertSame('approved', $approved->review_status);
    }

    public function test_category_backfill_marks_existing_news_source_articles(): void
    {
        $article = $this->article([
            'content_purpose' => Article::CONTENT_PURPOSE_WEBSITE,
        ]);
        Category::query()->whereKey($article->category_id)->update(['slug' => 'news-source']);

        $migration = require database_path('migrations/2026_12_14_000001_add_news_source_decoupling_fields.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('articles', 'content_purpose'));

        $migration->up();

        $this->assertTrue(Schema::hasColumn('articles', 'content_purpose'));
        $this->assertSame(
            Article::CONTENT_PURPOSE_NEWS_SOURCE,
            $article->fresh()->content_purpose,
        );
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'username' => uniqid('news_source_admin_'),
            'password' => 'secret-123',
            'email' => uniqid('news-source-').'@example.com',
            'display_name' => 'News Source Reviewer',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function article(array $attributes = []): Article
    {
        $category = Category::query()->create([
            'name' => uniqid('News source category '),
            'slug' => uniqid('news-source-test-'),
        ]);
        $author = Author::query()->create(['name' => uniqid('News source author ')]);

        return Article::query()->create(array_replace([
            'title' => '简体中文标题',
            'slug' => uniqid('news-source-article-'),
            'excerpt' => '简体中文摘要',
            'content' => '简体中文正文。',
            'keywords' => '简体中文关键词',
            'meta_description' => '简体中文描述',
            'category_id' => $category->getKey(),
            'author_id' => $author->getKey(),
            'status' => 'draft',
            'review_status' => 'pending',
        ], $attributes));
    }
}
