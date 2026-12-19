<?php

namespace App\Console\Commands;

use App\Models\BaileySession;
use App\Models\Message;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SendMessageToWhatsappAPI extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'message:send-to-api';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Kirim antrian pesan ke Baileys v7 WhatsApp API';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        \Illuminate\Support\Facades\Cache::put('message_queue:last_run', now()->toIso8601String(), 86400);

        // Add random "delay" in non-local environments
        if (env('APP_ENV') != 'local') {
            if (rand(1, 6) % 2 == 0) {
                return;
            }
        }

        $message = Message::where('sent', 0)->first();
        if (!$message) {
            $this->info('Tidak ada antrian pesan');
            return;
        }

        $this->useBaileysV7($message);
    }

    public function useBaileysV7($message)
    {
        $rawNumber = trim((string) $message->number);

        // Abaikan dan gagalkan jika target adalah WhatsApp Status, Broadcast list, atau Newsletter
        if (
            $rawNumber === '' ||
            $rawNumber === 'status@broadcast' ||
            str_ends_with($rawNumber, '@broadcast') ||
            str_ends_with($rawNumber, '@newsletter')
        ) {
            $error = 'Target WhatsApp Status / Broadcast / Newsletter tidak didukung untuk pengiriman pesan.';
            $message->update([
                'sent' => 99,
                'status' => 'FAILED',
                'error' => $error,
            ]);
            $this->error('[' . date('Y-m-d H:i:s') . '] Pengiriman pesan dibatalkan: ' . $error);
            return;
        }

        $isGroup = (bool) ($message->is_group ?? false) || str_ends_with($rawNumber, '@g.us');

        if ($isGroup) {
            $number = $rawNumber;
            $targetLabel = '[Grup ' . ($message->name ?: $number) . ']';
        } else {
            if ($rawNumber !== '' && $rawNumber[0] === '+') {
                $number = substr($rawNumber, 1);
            } elseif (str_starts_with($rawNumber, '62')) {
                $number = $rawNumber;
            } else {
                $number = '62' . ltrim($rawNumber, '0');
            }
            $targetLabel = '+' . $number;
        }

        $this->line('[' . date('Y-m-d H:i:s') . '] Mengirim pesan ke ' . $targetLabel);

        $originalSessionId = $message->sessionId !== null && trim((string) $message->sessionId) !== ''
            ? trim((string) $message->sessionId)
            : null;

        $primaryDevice = $originalSessionId ? BaileySession::find($originalSessionId) : null;
        $groupId = $primaryDevice?->group_id ?? $message->app?->group_id;

        $history = is_array($message->retry_history) ? $message->retry_history : [];
        $hadPriorFailure = ! empty($history);
        $triedIds = [];

        $appendHistory = function (string $sessionId, string $status, string $reason, bool $isFallback) use (&$history): void {
            $history[] = [
                'attempt' => count($history) + 1,
                'sessionId' => $sessionId,
                'status' => $status,
                'reason' => $reason,
                'is_fallback' => $isFallback,
                'at' => date('Y-m-d H:i:s'),
            ];
        };

        $nonDeviceFailure = false;

        // 1. Try primary assigned device first (if specified)
        if ($originalSessionId !== null) {
            $triedIds[] = $originalSessionId;

            if (! $primaryDevice) {
                $hadPriorFailure = true;
                $appendHistory(
                    $originalSessionId,
                    'failed',
                    "Device '{$originalSessionId}' tidak ditemukan di database.",
                    false
                );
                $this->warn("[" . date('Y-m-d H:i:s') . "] Device {$originalSessionId} tidak ditemukan, mencari device lain dalam kelompok...");
            } elseif (strtolower((string) $primaryDevice->status) !== 'connected') {
                $hadPriorFailure = true;
                $devStatus = $primaryDevice->status ?: 'Disconnected';
                $appendHistory(
                    $originalSessionId,
                    'failed',
                    "Device '{$originalSessionId}' belum terkoneksi (status: {$devStatus}).",
                    false
                );
                $this->warn("[" . date('Y-m-d H:i:s') . "] Device {$originalSessionId} status {$devStatus}, mencari device lain dalam kelompok...");
            } else {
                $res = $this->dispatchToBaileys($originalSessionId, $number, (string) $message->message);
                if ($res['ok']) {
                    if ($hadPriorFailure) {
                        $appendHistory(
                            $originalSessionId,
                            'success',
                            "Berhasil dikirim melalui device '{$originalSessionId}'.",
                            false
                        );
                    }

                    $message->update([
                        'sent' => 1,
                        'sessionId' => $originalSessionId,
                        'key' => $res['key'],
                        'status' => 'PENDING',
                        'error' => null,
                        'retry_history' => ! empty($history) ? $history : null,
                    ]);
                    $this->info('[' . date('Y-m-d H:i:s') . '] Pengiriman pesan Sukses!');
                    return;
                }

                $hadPriorFailure = true;
                $appendHistory($originalSessionId, 'failed', $res['error'], false);

                if (! $res['device_unconnected']) {
                    $nonDeviceFailure = true;
                } else {
                    $this->warn("[" . date('Y-m-d H:i:s') . "] Gagal via {$originalSessionId} ({$res['error']}), mencoba device lain dalam kelompok...");
                }
            }
        }

        // 2. Try connected devices within the same group (auto-assign or failover)
        if (! $nonDeviceFailure) {
            $candidatesQuery = BaileySession::whereRaw("LOWER(status) = 'connected'")
                ->when(! empty($triedIds), fn ($q) => $q->whereNotIn('id', $triedIds));

            if ($groupId !== null) {
                $candidatesQuery->where('group_id', $groupId);
            } elseif (env('SEND_ONLY_FROM_DEVICE_GROUP', true)) {
                $candidatesQuery->whereRaw('1 = 0');
            }

            $candidates = $candidatesQuery->inRandomOrder()->pluck('id')->toArray();

            // Preserve legacy fallback when no sessionId was forced, SEND_ONLY_FROM_DEVICE_GROUP=false, and group has no connected device
            if (
                empty($candidates) &&
                $originalSessionId === null &&
                ! env('SEND_ONLY_FROM_DEVICE_GROUP', true) &&
                $groupId !== null
            ) {
                $candidates = BaileySession::whereRaw("LOWER(status) = 'connected'")
                    ->when(! empty($triedIds), fn ($q) => $q->whereNotIn('id', $triedIds))
                    ->inRandomOrder()
                    ->pluck('id')
                    ->toArray();
            }

            $fallbackAttempts = 0;
            $maxFallbackAttempts = 1;

            foreach ($candidates as $candidateId) {
                $isFallback = ($originalSessionId !== null) || (count($triedIds) > 0);
                if ($isFallback && $fallbackAttempts >= $maxFallbackAttempts) {
                    break;
                }
                if ($isFallback) {
                    $fallbackAttempts++;
                }

                $triedIds[] = $candidateId;

                $res = $this->dispatchToBaileys($candidateId, $number, (string) $message->message);
                if ($res['ok']) {
                    if ($hadPriorFailure) {
                        $reasonText = ($originalSessionId !== null && $candidateId !== $originalSessionId)
                            ? "Dialihkan dari '{$originalSessionId}' ke device '{$candidateId}' (satu kelompok) dan berhasil dikirim."
                            : "Berhasil dikirim melalui device '{$candidateId}'.";

                        $appendHistory($candidateId, 'success', $reasonText, $isFallback);
                    }

                    $message->update([
                        'sent' => 1,
                        'sessionId' => $candidateId,
                        'key' => $res['key'],
                        'status' => 'PENDING',
                        'error' => null,
                        'retry_history' => ! empty($history) ? $history : null,
                    ]);
                    $this->info('[' . date('Y-m-d H:i:s') . "] Pengiriman pesan Sukses via {$candidateId}!");
                    return;
                }

                $hadPriorFailure = true;
                $appendHistory($candidateId, 'failed', $res['error'], $isFallback);

                if (! $res['device_unconnected']) {
                    $nonDeviceFailure = true;
                    break;
                }
            }
        }

        // 3. All attempts failed or no connected device found in group
        if (empty($history)) {
            $finalError = $message->app
                ? 'Tidak ada Device yang terhubung dari [' . $message->app->name . ']'
                : 'Tidak ada Device yang terhubung dalam kelompok ini.';
        } else {
            $lastEntry = end($history);
            $lastReason = $lastEntry['reason'] ?? 'Unknown error';
            if ($originalSessionId !== null && count($triedIds) === 1 && ! $nonDeviceFailure) {
                $finalError = "{$lastReason} Tidak ada device lain yang terhubung dalam satu kelompok.";
            } elseif (count($history) > 1) {
                $finalError = 'Gagal mengirim setelah ' . count($history) . " percobaan. Terakhir: {$lastReason}";
            } else {
                $finalError = $lastReason;
            }
        }

        $message->update([
            'sent' => 99,
            'status' => 'FAILED',
            'error' => $finalError,
            'retry_history' => ! empty($history) ? $history : null,
        ]);

        $this->error('[' . date('Y-m-d H:i:s') . '] Pengiriman pesan GAGAL. ' . $finalError);
        TelegramService::sendNotifikasi('[' . date('Y-m-d H:i:s') . '] Error: Gagal mengirim pesan ke ' . $targetLabel . '. Reason: ' . $finalError);
        Log::error('Gagal mengirim pesan ke ' . $targetLabel . '. Reason: ' . $finalError);
    }

    /**
     * Dispatch a single message payload to the Baileys v7 HTTP service.
     *
     * @return array{ok: bool, device_unconnected: bool, key: ?string, error: ?string}
     */
    protected function dispatchToBaileys(string $sessionId, string $number, string $text): array
    {
        try {
            $httpResponse = Http::withHeaders([
                'authorization' => 'Bearer ' . env('BAILEYS_V7_API_KEY'),
            ])->withBody(
                json_encode([
                    'id' => $sessionId,
                    'number' => $number,
                    'message' => $text,
                ]),
                'application/json'
            )->post(
                rtrim((string) env('BAILEYS_V7_API_URL'), '/') . '/api/message/send'
            );

            $statusCode = $httpResponse->status();
            $body = $httpResponse->json() ?? [];

            if (isset($body['status']) && $body['status'] === true) {
                return [
                    'ok' => true,
                    'device_unconnected' => false,
                    'key' => $body['key']['id'] ?? null,
                    'error' => null,
                ];
            }

            $errMsg = (string) ($body['message'] ?? $body['error'] ?? "HTTP {$statusCode}");
            $isDeviceUnconnected = ($statusCode === 503) || (bool) preg_match(
                '/not connected|belum terkoneksi|tidak ditemukan|session not found|connection closed/i',
                $errMsg
            );

            return [
                'ok' => false,
                'device_unconnected' => $isDeviceUnconnected,
                'key' => null,
                'error' => $errMsg,
            ];
        } catch (ConnectionException $e) {
            return [
                'ok' => false,
                'device_unconnected' => false,
                'key' => null,
                'error' => $e->getMessage(),
            ];
        }
    }
}
