<?php

namespace App\Services;

use App\Models\Facility;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class YoyakuApiService
{
    private ?string $contactNoteError = null;

    public function contactNoteDeliveryError(): ?string { return $this->contactNoteError; }

    private string $baseUrl;
    private int    $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.houkago_plus.base_url') ?? '', '/');
        $this->timeout = (int) config('services.houkago_plus.timeout', 5);
    }

    /**
     * 当該施設に紐付くトークンで Http クライアントを構築
     */
    private function client(?int $facilityId = null, ?string $expectedTokenHash = null): ?PendingRequest
    {
        // Every request must identify its facility and use only that facility's
        // credentials. A global token could silently address another business.
        if ($facilityId === null || $facilityId <= 0 || empty($this->baseUrl)) {
            return null;
        }
        $token = Facility::whereKey($facilityId)->value('yoyaku_api_token');
        if ($expectedTokenHash !== null && !hash_equals($expectedTokenHash, hash('sha256', (string) $token))) {
            throw new \RuntimeException('Outbound integration credentials changed');
        }
        if (!is_string($token) || trim($token) === '') {
            return null;
        }
        return Http::withToken($token)->acceptJson()->timeout($this->timeout);
    }

    /**
     * 指定日・事業所の送迎予約一覧
     */
    public function getDailySchedule(string $date, int $businessId, ?int $facilityId = null): ?array
    {
        $client = $this->client($facilityId);
        if (!$client) return null;

        return $this->safe(fn() =>
            $client->get("{$this->baseUrl}/api/schedule/daily", [
                'date'        => $date,
                'business_id' => $businessId,
            ])
        );
    }

    /** Read the reservation dates and account coverage with the facility's credentials. */
    public function getBillingReservationEvidence(array $dates, int $businessId, int $facilityId, string $expectedTokenHash): array
    {
        $options = $this->client($facilityId, $expectedTokenHash)?->withoutRedirecting()->timeout(min($this->timeout, 4))->getOptions();
        if (!$options) {
            return ['accounts' => null, 'days' => array_fill_keys($dates, null)];
        }
        $responses = Http::pool(function (Pool $pool) use ($dates, $options, $businessId) {
            $pool->as('accounts')->withOptions($options)->get($this->baseUrl.'/api/users', ['business_id' => $businessId]);
            foreach ($dates as $date) {
                $pool->as($date)->withOptions($options)->get($this->baseUrl.'/api/schedule/daily', [
                    'date' => $date, 'business_id' => $businessId, 'include_service_times' => 1,
                ]);
            }
        }, concurrency: 6);
        $list = function (string $key) use ($responses): ?array {
            $response = $responses[$key] ?? null;
            $body = $response instanceof Response && $response->successful() ? $response->json() : null;
            return is_array($body) && array_is_list($body) ? $body : null;
        };

        // Preserve the distinction between a failed connection and an invalid service response.
        $offline = array_values(array_filter($dates, static fn ($date) =>
            ($responses[$date] ?? null) instanceof \Illuminate\Http\Client\ConnectionException));
        return ['accounts' => $list('accounts'), 'days' => array_combine($dates, array_map($list, $dates)),
            'offline' => $offline];
    }

    public function transportGrid(string $method, array $payload, int $facilityId): array
    {
        $client = $this->client($facilityId);
        abort_unless($client, 503, 'p-yoyakuに接続できません。連携設定を確認してください。');
        $client->timeout(max($this->timeout, 30));
        try {
            $response = $method === 'GET'
                ? $client->get("{$this->baseUrl}/api/transport/grid", $payload)
                : $client->put("{$this->baseUrl}/api/transport/grid", $payload);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            abort(503, '通信結果を確認できません。入力内容を控え、最新の一覧を確認してください。');
        }
        if ($response->status() === 422) {
            $errors = $response->json('errors');
            throw \Illuminate\Validation\ValidationException::withMessages(is_array($errors) && $errors ? $errors : ['grid' => '予約内容を確認してください。']);
        }
        abort_unless($response->successful(), 503, 'p-yoyakuから取得・保存できませんでした。最新の一覧を確認してください。');
        $data = $response->json();
        if ($method === 'GET') {
            abort_unless(is_array($data) && ($data['business_id'] ?? null) === $payload['business_id']
                && ($data['date'] ?? null) === $payload['date'] && is_array($data['rows'] ?? null)
                && is_array($data['times'] ?? null) && is_array($data['staff'] ?? null) && is_array($data['locations'] ?? null), 503);
        } else abort_unless(is_array($data) && ($data['ok'] ?? null) === true, 503);
        return $data;
    }

    public function absences(string $method, array $payload, int $facilityId, bool $calendar = false): array
    {
        $client = $this->client($facilityId);
        abort_unless($client,503,'欠席連携に接続できません。');
        $url = $this->baseUrl.'/api/absences/'.($calendar ? 'calendar' : 'data');
        try { $response = $method === 'GET' ? $client->get($url,$payload) : $client->put($url,$payload); }
        catch (\Illuminate\Http\Client\ConnectionException $e) { abort(503,'欠席連絡の取得・保存結果を確認できません。再読み込みで保存結果を確認してください。'); }
        if ($response->status() === 422) throw \Illuminate\Validation\ValidationException::withMessages($response->json('errors') ?: ['absence'=>'入力内容を確認してください。']);
        abort_unless($response->successful(),503,'欠席連絡を取得・保存できません。両アプリの更新・連携設定を確認してください。');
        $data=$response->json();
        if($method === 'GET') {
            abort_unless(is_array($data) && ($data['business_id'] ?? null)===$payload['business_id'],503);
            if($calendar) abort_unless(array_key_exists('calendar',$data) && ($data['calendar']===null || is_array($data['calendar'])),503);
            else abort_unless(($data['date'] ?? null)===$payload['date'] && is_array($data['rows'] ?? null) && is_array($data['children'] ?? null),503);
        }
        else abort_unless(is_array($data) && ($data['ok'] ?? null) === true,503);
        return $data;
    }

    public function getTransport(string $date, int $businessId, int $facilityId): ?array
    {
        $client = $this->client($facilityId);
        if (!$client) return null;
        $data = $this->safe(fn () => $client->get("{$this->baseUrl}/api/transport/daily", [
            'date' => $date, 'business_id' => $businessId,
        ]));
        if (!is_array($data) || ($data['business_id'] ?? null) !== $businessId
            || !is_array($data['staff'] ?? null) || !is_array($data['reservations'] ?? null)) return null;
        return $data;
    }

    public function assignTransport(array $payload, int $facilityId): void
    {
        $client = $this->client($facilityId);
        if (!$client) throw new \RuntimeException('p-yoyakuに接続できません。連携設定を確認してください。');
        try {
            $response = $client->put("{$this->baseUrl}/api/transport/assignment", $payload);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new \RuntimeException('保存結果を確認できません。一覧を更新して担当を確認してください。');
        }
        if ($response->status() === 422 || $response->status() === 409) {
            throw new \RuntimeException('担当または予約が変更されています。一覧を更新し、担当を選び直してください。');
        }
        if (!$response->successful() || $response->json('ok') !== true) {
            throw new \RuntimeException('p-yoyakuに保存できませんでした。接続・権限・予約内容を確認してください。');
        }
    }

    /**
     * 実績一覧（乗降時刻付き）
     */
    public function getActuals(string $date, int $businessId, ?int $facilityId = null): ?array
    {
        $client = $this->client($facilityId);
        if (!$client) return null;

        return $this->safe(fn() =>
            $client->get("{$this->baseUrl}/api/schedule/actuals", [
                'date'        => $date,
                'business_id' => $businessId,
            ])
        );
    }

    /**
     * 予約作成（冪等: external_ref を渡すと upsert）
     */
    public function createBooking(array $payload, ?int $facilityId = null): ?array
    {
        $client = $this->client($facilityId);
        if (!$client) return null;

        return $this->safe(fn() =>
            $client->post("{$this->baseUrl}/api/yoyaku", $payload)
        );
    }

    /** No fallback to legacy create: an unconfirmed cancellation must fail visibly. */
    public function syncBooking(array $payload, int $facilityId, ?string $expectedTokenHash = null): ?string
    {
        $client = $this->client($facilityId, $expectedTokenHash);
        if (!$client) throw new \RuntimeException('Booking synchronization failed');
        try {
            $response=$client->put("{$this->baseUrl}/api/integration/bookings",$payload);
            if (!$response->successful() || $response->json('ok')!==true
                || !is_bool($response->json('applied'))) {
                throw new \RuntimeException('Booking synchronization failed');
            }
            $token=$response->json('cancellation_token');
            if ($token!==null && (!is_string($token) || !\Illuminate\Support\Str::isUuid($token))) {
                throw new \RuntimeException('Booking synchronization failed');
            }
            return $token;
        } catch (\Throwable $e) {
            throw new \RuntimeException('Booking synchronization failed');
        }
    }

    public function updateBooking(int $yoyakuId, array $payload, ?int $facilityId = null): ?array
    {
        $client = $this->client($facilityId);
        if (!$client) return null;

        return $this->safe(fn() =>
            $client->put("{$this->baseUrl}/api/yoyaku/{$yoyakuId}", $payload)
        );
    }

    public function deleteBooking(int $yoyakuId, ?int $facilityId = null): bool
    {
        $client = $this->client($facilityId);
        if (!$client) return false;

        $result = $this->safe(fn() =>
            $client->delete("{$this->baseUrl}/api/yoyaku/{$yoyakuId}")
        );
        return $result !== null;
    }

    /**
     * 連絡帳を p-yoyaku へ配信（冪等: external_ref で upsert）。
     * 保護者に公開する内容のみを送ること（内部の見立ては送らない）。
     */
    public function upsertContactNote(array $payload, ?int $facilityId = null, ?string $expectedTokenHash = null): ?array
    {
        $this->contactNoteError = null;
        $client = $this->client($facilityId, $expectedTokenHash);
        if (!$client) { $this->contactNoteError = 'not_configured'; return null; }
        try {
            $response = $client->post("{$this->baseUrl}/api/contact-notes", $payload);
            if (!$response->successful()) {
                $this->contactNoteError = match (true) {
                    in_array($response->status(), [401, 403], true) => 'authentication',
                    $response->serverError() => 'remote_error',
                    default => 'rejected',
                };
                return null;
            }
            $result = $response->json();
            if (!is_array($result)) { $this->contactNoteError = 'invalid_response'; return null; }
            return $result;
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $this->contactNoteError = 'unreachable';
        } catch (\Throwable $e) {
            $this->contactNoteError = 'delivery_failed';
        }
        return null;
    }

    /**
     * p-yoyaku 側の利用者(児童)一覧。既存アカウントとの突合参照用
     */
    public function listUsers(int $businessId, ?int $facilityId = null): ?array
    {
        $client = $this->client($facilityId);
        if (!$client) return null;

        return $this->safe(fn() =>
            $client->get("{$this->baseUrl}/api/users", [
                'business_id' => $businessId,
            ])
        );
    }

    /**
     * p-yoyaku 側に利用者(児童)アカウントを作成（冪等: external_ref を渡すと upsert）。
     * 新規作成時のみレスポンスに平文パスワードが含まれる。
     */
    public function createUser(array $payload, ?int $facilityId = null, ?string $expectedTokenHash = null): ?array
    {
        $client = $this->client($facilityId, $expectedTokenHash);
        if (!$client) return null;

        return $this->safe(fn() =>
            $client->post("{$this->baseUrl}/api/users", $payload)
        );
    }

    /**
     * Http 呼び出しの共通例外ハンドリング
     */
    private function safe(\Closure $fn): ?array
    {
        try {
            $response = $fn();
            if ($response->successful()) {
                return $response->json();
            }
            Log::warning('YoyakuAPI: non-2xx', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);
            return null;
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('YoyakuAPI: connection failed', ['message' => $e->getMessage()]);
            return null;
        } catch (\Throwable $e) {
            Log::error('YoyakuAPI: unexpected error', ['message' => $e->getMessage()]);
            return null;
        }
    }
}
