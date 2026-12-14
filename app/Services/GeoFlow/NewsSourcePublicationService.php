<?php

namespace App\Services\GeoFlow;

use App\Models\Article;
use App\Models\ArticleRiskScan;
use Illuminate\Support\Arr;

class NewsSourcePublicationService
{
    public const PURPOSE_WEBSITE = 'website';

    public const PURPOSE_NEWS_SOURCE = 'news_source';

    public const PURPOSES = [self::PURPOSE_WEBSITE, self::PURPOSE_NEWS_SOURCE];

    public function __construct(private readonly ArticleRiskScanner $riskScanner) {}

    /** @return array{eligible:bool, reasons:list<string>, risk_status:?string, risk_fresh:bool, risk_findings:list<array<string, mixed>>} */
    public function eligibility(Article $article): array
    {
        $scan = $article->latestRiskScan()->first();
        $currentHash = $this->riskScanner->contentHash([
            'title' => $article->title,
            'excerpt' => $article->excerpt,
            'content' => $article->content,
            'keywords' => $article->keywords,
            'meta_description' => $article->meta_description,
        ]);
        $riskFresh = $scan instanceof ArticleRiskScan
            && hash_equals($scan->content_hash, $currentHash)
            && $this->riskScanner->isFresh($article, $scan);
        $reasons = [];
        $nonSimplifiedFindings = [];

        if (! config('geoflow.news_source_decoupling_enabled', true)) {
            $reasons[] = 'feature_disabled';
        }
        if ((string) $article->content_purpose !== self::PURPOSE_NEWS_SOURCE) {
            $reasons[] = 'content_purpose_not_news_source';
        }
        if (! in_array((string) $article->review_status, ['approved', 'auto_approved'], true)) {
            $reasons[] = 'review_not_approved';
        }
        if (! $riskFresh) {
            $reasons[] = 'risk_scan_required';
        } elseif ($scan->status === 'blocked') {
            $reasons[] = 'risk_blocked';
            $nonSimplifiedFindings = array_values(array_filter(
                is_array($scan->matches) ? $scan->matches : [],
                static fn (array $match): bool => ($match['category'] ?? null) === 'non_simplified_chinese',
            ));
            if ($nonSimplifiedFindings !== []) {
                $reasons[] = 'non_simplified_chinese';
            }
        } elseif ($scan->status === 'warning') {
            if ((string) $article->review_status !== 'approved'
                || ! $scan->is_overridden
                || trim((string) $scan->override_reason) === '') {
                $reasons[] = 'risk_release_confirmation_required';
            }
        } elseif ($scan->status !== 'clean' || (int) $scan->match_count !== 0) {
            $reasons[] = 'risk_clean_scan_required';
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'risk_status' => $scan?->status,
            'risk_fresh' => $riskFresh,
            'risk_findings' => $nonSimplifiedFindings ?? [],
        ];
    }

    /** @param array<string, mixed> $riskResult @return array<string, mixed> */
    public function snapshot(Article $article, array $riskResult): array
    {
        return [
            'article_id' => (int) $article->getKey(),
            'content_purpose' => (string) $article->content_purpose,
            'news_version' => $article->news_version,
            'content_hash' => (string) ($riskResult['content_hash'] ?? ''),
            'risk_result' => Arr::only($riskResult, ['status', 'match_count', 'matches', 'content_hash', 'dictionary_hash']),
            'checked_at' => now()->toAtomString(),
        ];
    }

    /** @param array<string, mixed>|null $snapshot */
    public function snapshotIsFresh(Article $article, ?array $snapshot): bool
    {
        $scan = $article->latestRiskScan()->first();
        $currentHash = $this->riskScanner->contentHash([
            'title' => $article->title,
            'excerpt' => $article->excerpt,
            'content' => $article->content,
            'keywords' => $article->keywords,
            'meta_description' => $article->meta_description,
        ]);

        return is_array($snapshot)
            && $scan instanceof ArticleRiskScan
            && hash_equals($scan->content_hash, $currentHash)
            && (int) ($snapshot['article_id'] ?? 0) === (int) $article->getKey()
            && (string) ($snapshot['content_purpose'] ?? '') === (string) $article->content_purpose
            && (string) ($snapshot['news_version'] ?? '') === (string) $article->news_version
            && hash_equals((string) ($snapshot['content_hash'] ?? ''), $scan->content_hash)
            && hash_equals((string) data_get($snapshot, 'risk_result.content_hash', ''), $scan->content_hash)
            && $this->riskScanner->isFresh($article, $scan)
            && (string) data_get($snapshot, 'risk_result.status') !== 'blocked';
    }
}
