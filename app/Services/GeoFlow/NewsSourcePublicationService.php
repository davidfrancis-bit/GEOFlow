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

    /** @return array{eligible:bool, reasons:list<string>, risk_status:?string, risk_fresh:bool} */
    public function eligibility(Article $article): array
    {
        $scan = $article->latestRiskScan()->first();
        $riskFresh = $scan instanceof ArticleRiskScan && app(ArticleRiskScanner::class)->isFresh($article, $scan);
        $reasons = [];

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
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'risk_status' => $scan?->status,
            'risk_fresh' => $riskFresh,
        ];
    }

    /** @param array<string, mixed> $riskResult @return array<string, mixed> */
    public function snapshot(Article $article, array $riskResult): array
    {
        return [
            'article_id' => (int) $article->getKey(),
            'content_purpose' => (string) $article->content_purpose,
            'news_version' => $article->news_version,
            'content_hash' => $article->reviewContentHash(),
            'risk_result' => Arr::only($riskResult, ['status', 'match_count', 'matches', 'content_hash', 'dictionary_hash']),
            'checked_at' => now()->toAtomString(),
        ];
    }

    /** @param array<string, mixed>|null $snapshot */
    public function snapshotIsFresh(Article $article, ?array $snapshot): bool
    {
        return is_array($snapshot)
            && (int) ($snapshot['article_id'] ?? 0) === (int) $article->getKey()
            && (string) ($snapshot['content_purpose'] ?? '') === (string) $article->content_purpose
            && (string) ($snapshot['news_version'] ?? '') === (string) $article->news_version
            && hash_equals((string) ($snapshot['content_hash'] ?? ''), $article->reviewContentHash())
            && (string) data_get($snapshot, 'risk_result.status') !== 'blocked';
    }
}
