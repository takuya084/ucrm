<?php

namespace App\Services\Billing\Nhif;

use App\Models\AuditLog;
use App\Models\CopaymentCapManagement;
use App\Models\NhifCapResultEvent;
use Illuminate\Support\Collection;

/**
 * 上限額管理結果票（K411）の作成区分を、国保連とのやりとりの記録から決める。
 *
 * 根拠: インタフェース仕様書 事業所編 2.1.3.4（障害児）※1・(7) 利用者負担上限額管理結果票情報レコード作成方法
 *   1:新規 … 当該サービス提供年月の中で初めて送付する場合、返戻となった結果票を再提出する場合
 *   2:修正 … 一度決定した結果票の内容に変更が発生し、再度送付する場合（基本情報レコード単位に修正後の最新レコード）
 *   3:取消 … 一度決定した情報自体を取り消す場合（基本情報レコードのみ）。同一キーの取消と新規を同一ファイルに作らない
 *
 * CSVを作った・ダウンロードしただけでは送付したことにならない。送付・受付・審査の結果が記録されていない場合は推測せず止める。
 */
class CapResultRevision
{
    public const NEW = '1';
    public const REVISION = '2';
    public const CANCEL = '3';

    /** 結果（送付の後に起きたこと） */
    private const OUTCOMES = ['accepted', 'rejected', 'decided', 'returned'];

    /**
     * @return array{category: ?string, issue: ?string, state: string}
     *   category が null で issue も null のときは、決定済みの内容から変わっていないため送付しない
     */
    public function decide(CopaymentCapManagement $management, string $contentSha256): array
    {
        $events = $this->events($management);
        $decided = $events->where('kind', 'decided')->last();
        $lastSent = $events->where('kind', 'sent')->last();

        $cancel = $events->where('kind', 'cancel_requested')->last();
        if ($cancel && (!$lastSent || $cancel->id > $lastSent->id)) {
            return $decided && $cancel->id > $decided->id
                ? ['category' => self::CANCEL, 'issue' => null, 'state' => 'cancel']
                : ['category' => null, 'issue' => 'nhif_cap_result_cancel_before_decision', 'state' => 'cancel_before_decision'];
        }

        if (!$lastSent) {
            return ['category' => self::NEW, 'issue' => null, 'state' => 'first'];
        }

        $outcome = $events->filter(fn ($e) => $e->id > $lastSent->id && in_array($e->kind, self::OUTCOMES, true))->last();
        if (!$outcome) {
            return ['category' => null, 'issue' => 'nhif_cap_result_outcome_unknown', 'state' => 'outcome_unknown'];
        }

        $sentCategory = $this->sentCategory($events, $lastSent);
        return match ($outcome->kind) {
            'accepted' => ['category' => null, 'issue' => 'nhif_cap_result_under_review', 'state' => 'under_review'],
            // 受付できなかった（取込・受付のエラー）送付は、届いていないものとして同じ区分で作り直す
            'rejected' => ['category' => $sentCategory ?? self::NEW, 'issue' => null, 'state' => 'rejected'],
            // 返戻の再提出は新規。決定済みの内容を修正した結果票の返戻は、仕様上の扱いが確認できないため止める
            'returned' => $sentCategory === self::REVISION || $sentCategory === self::CANCEL
                ? ['category' => null, 'issue' => 'nhif_cap_result_state_unclear', 'state' => 'returned_revision']
                : ['category' => self::NEW, 'issue' => null, 'state' => 'returned'],
            'decided' => $this->afterDecision($events, $outcome, $contentSha256),
        };
    }

    /** 決定済み。内容が同じなら送付しない。変わっていれば理由を記録したうえで修正 */
    private function afterDecision(Collection $events, NhifCapResultEvent $decided, string $contentSha256): array
    {
        if ($sentCategory = $this->sentCategory($events, $events->where('kind', 'sent')->last())) {
            if ($sentCategory === self::CANCEL) {
                // 取消が決定した後は送付しない。改めて結果票を送る理由が記録されたら、別のファイルで新規として送る
                // （同一キーの取消と新規を同じファイルに作らない）
                $again = $events->filter(fn ($e) => $e->kind === 'revision_requested' && $e->id > $decided->id)->last();
                return $again
                    ? ['category' => self::NEW, 'issue' => null, 'state' => 'after_cancel']
                    : ['category' => null, 'issue' => null, 'state' => 'cancelled'];
            }
        }
        $baseline = $this->sentContent($events, $decided);
        if ($baseline !== null && hash_equals($baseline, $contentSha256)) {
            return ['category' => null, 'issue' => null, 'state' => 'decided_unchanged'];
        }
        $reason = $events->filter(fn ($e) => $e->kind === 'revision_requested' && $e->id > $decided->id)->last();
        return $reason
            ? ['category' => self::REVISION, 'issue' => null, 'state' => 'revision']
            : ['category' => null, 'issue' => 'nhif_cap_result_revision_reason_required', 'state' => 'revision_reason_required'];
    }

    /** 送付した結果票の作成区分（送付の直前に作成したもの） */
    private function sentCategory(Collection $events, ?NhifCapResultEvent $sent): ?string
    {
        if (!$sent) {
            return null;
        }
        $generated = $this->generatedFor($events, $sent);
        return $generated?->payload['category'] ?? null;
    }

    /** 決定した内容＝決定の前に送付した結果票の内容 */
    private function sentContent(Collection $events, NhifCapResultEvent $decided): ?string
    {
        $sent = $events->filter(fn ($e) => $e->kind === 'sent' && $e->id < $decided->id)->last();
        return $sent ? $this->generatedFor($events, $sent)?->content_sha256 : null;
    }

    private function generatedFor(Collection $events, NhifCapResultEvent $sent): ?NhifCapResultEvent
    {
        if ($sent->billing_export_id) {
            $linked = $events->filter(fn ($e) => $e->kind === 'generated' && $e->billing_export_id === $sent->billing_export_id)->last();
            if ($linked) {
                return $linked;
            }
        }
        return $events->filter(fn ($e) => $e->kind === 'generated' && $e->id < $sent->id)->last();
    }

    public function events(CopaymentCapManagement $management): Collection
    {
        return NhifCapResultEvent::where('copayment_cap_management_id', $management->id)->orderBy('id')->get();
    }

    /** 作成した結果票の内容の写しを記録する（作成区分・送付先ファイル） */
    public function recordGenerated(CopaymentCapManagement $management, string $category, array $content, string $contentSha256, ?int $exportId, ?int $userId): NhifCapResultEvent
    {
        return $this->append($management, 'generated', now('Asia/Tokyo')->toDateString(), null, ['category' => $category, 'content' => $content], $contentSha256, $exportId, $userId);
    }

    /**
     * 職員が記録する出来事。順序の誤り（送付前の決定など）は記録しない。
     */
    public function record(CopaymentCapManagement $management, string $kind, string $date, ?string $reason, ?int $userId, ?int $exportId = null): NhifCapResultEvent
    {
        $events = $this->events($management);
        $lastSent = $events->where('kind', 'sent')->last();
        $ok = match ($kind) {
            'sent' => $events->contains(fn ($e) => $e->kind === 'generated' && (!$lastSent || $e->id > $lastSent->id)),
            'accepted', 'rejected', 'decided', 'returned' => $lastSent !== null
                && !$events->contains(fn ($e) => $e->id > $lastSent->id && in_array($e->kind, ['rejected', 'decided', 'returned'], true)),
            'revision_requested', 'cancel_requested' => $events->contains(fn ($e) => $e->kind === 'decided') && trim((string) $reason) !== '',
            default => false,
        };
        if (!$ok) {
            \App\Services\Billing\IssueCatalog::raise('nhif_cap_result_event_order', ['month' => $management->year_month]);
        }
        return $this->append($management, $kind, $date, $reason, null, null, $exportId, $userId);
    }

    private function append(CopaymentCapManagement $management, string $kind, string $date, ?string $reason, ?array $payload, ?string $sha, ?int $exportId, ?int $userId): NhifCapResultEvent
    {
        $event = NhifCapResultEvent::create([
            'facility_id' => $management->managing_facility_id,
            'copayment_cap_management_id' => $management->id,
            'kind' => $kind,
            'occurred_on' => $date,
            'reason' => $reason,
            'payload' => $payload,
            'content_sha256' => $sha,
            'billing_export_id' => $exportId,
            'recorded_by' => $userId,
        ]);
        AuditLog::record('billing.cap_result_'.$kind, $management, null, ['event_id' => $event->id, 'date' => $date, 'export_id' => $exportId, 'category' => $payload['category'] ?? null]);
        return $event;
    }
}
