<?php

namespace App\Livewire;

use App\Models\BaileySession;
use App\Models\Group;
use App\Services\BaileysService;
use App\Services\Pm2Service;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Device WhatsApp')]
class DeviceManager extends Component
{
    public string $groupFilter = '';

    public string $statusFilter = 'all';

    // Create Modal
    public bool $showCreateModal = false;

    public string $deviceId = '';

    public string $groupId = '';

    // QR Zoom Modal
    public ?string $zoomQrId = null;

    // Last error message returned by Baileys per device ID
    public array $deviceErrors = [];

    protected function applySessionState(BaileySession $device, array $res): string
    {
        if (! empty($res['connected'])) {
            $device->update([
                'status' => 'Connected',
                'qr' => '',
                'disconnected_at' => null,
            ]);
            unset($this->deviceErrors[$device->id]);

            return 'Connected';
        }

        if (! empty($res['qr'])) {
            $device->update([
                'status' => 'Pending',
                'qr' => $res['qr'],
            ]);
            unset($this->deviceErrors[$device->id]);

            return 'QR';
        }

        if (! empty($res['connecting'])) {
            if ($device->status !== 'Pending') {
                $device->update(['status' => 'Pending']);
            }
            if (! empty($res['lastError'])) {
                $this->deviceErrors[$device->id] = $res['lastError'];
            } else {
                unset($this->deviceErrors[$device->id]);
            }

            return 'Pending';
        }

        $device->update([
            'status' => 'Disconnected',
            'qr' => '',
            'disconnected_at' => $device->disconnected_at ?: now(),
        ]);

        $err = $res['lastError'] ?? ($res['message'] ?? null);
        if ($err && $err !== 'credentials present (not connected)' && $err !== 'session not found') {
            $this->deviceErrors[$device->id] = $err;
        }

        return 'Disconnected';
    }

    protected function allowedGroupIds(): ?array
    {
        $user = auth()->user();
        if ($user->isAdmin()) {
            return null;
        }

        return $user->managedGroupIds();
    }

    public function canManage(BaileySession $device): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return $user->isAdmin() || (int) $device->user_id === (int) $user->id;
    }

    public function openCreateModal(): void
    {
        $this->resetValidation();
        $this->deviceId = '';
        $this->groupId = '';
        $this->showCreateModal = true;
    }

    public function createDevice(BaileysService $baileys): void
    {
        $this->validate([
            'deviceId' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9 _.-]+$/', 'unique:bailey_sessions,id'],
            'groupId' => ['required', 'integer', 'exists:groups,id'],
        ], [
            'deviceId.regex' => 'Nama device hanya boleh huruf, angka, spasi, titik, strip, atau underscore.',
            'deviceId.unique' => 'Nama device sudah digunakan.',
        ], [
            'deviceId' => 'Nama Device',
            'groupId' => 'Kelompok',
        ]);

        $allowed = $this->allowedGroupIds();
        if ($allowed !== null && ! in_array((int) $this->groupId, $allowed, true)) {
            $this->addError('groupId', 'Anda tidak memiliki izin untuk kelompok ini.');

            return;
        }

        $res = $baileys->createSession(trim($this->deviceId));

        $device = BaileySession::create([
            'id' => trim($this->deviceId),
            'group_id' => (int) $this->groupId,
            'user_id' => auth()->id(),
            'status' => 'Pending',
        ]);

        $this->showCreateModal = false;

        if (! empty($res['status'])) {
            $state = $this->applySessionState($device, $res);
            $msg = match ($state) {
                'Connected' => "Device {$this->deviceId} langsung tersambung.",
                'QR' => "Device {$this->deviceId} dibuat. Silakan scan QR Code.",
                'Pending' => "Device {$this->deviceId} dibuat. Tunggu QR muncul untuk scan.",
                default => "Device {$this->deviceId} dibuat namun gagal terhubung: " . ($this->deviceErrors[$device->id] ?? 'Periksa log Baileys.'),
            };
            $this->dispatch('notify', type: $state === 'Disconnected' ? 'error' : 'success', message: $msg);
        } else {
            $this->dispatch('notify', type: 'error', message: $res['message'] ?? 'Device tersimpan di DB, tetapi gagal menghubungi engine Baileys.');
        }
    }

    public function reconnectDevice(string $id, BaileysService $baileys, bool $reset = false): void
    {
        $device = BaileySession::findOrFail($id);
        if (! $this->canManage($device)) {
            $this->dispatch('notify', type: 'error', message: 'Anda tidak memiliki izin mengelola device ini.');

            return;
        }

        $device->update(['status' => 'Pending', 'qr' => '']);
        unset($this->deviceErrors[$id]);

        $res = $baileys->reconnectSession($id, $reset);

        if (! empty($res['status'])) {
            $state = $this->applySessionState($device, $res);
            match ($state) {
                'Connected' => $this->dispatch('notify', type: 'success', message: "Device {$id} berhasil tersambung kembali."),
                'QR' => $this->dispatch('notify', type: 'success', message: "QR Code untuk {$id} siap. Silakan scan dengan WhatsApp."),
                'Pending' => $this->dispatch('notify', type: 'success', message: "Reconnect {$id} sedang diproses. Tunggu beberapa detik."),
                default => $this->dispatch('notify', type: 'error', message: "Reconnect {$id} berhenti: " . ($this->deviceErrors[$id] ?? ($res['message'] ?? 'Koneksi ditolak WhatsApp.'))),
            };
        } else {
            $device->update(['status' => 'Disconnected', 'qr' => '', 'disconnected_at' => now()]);
            $this->deviceErrors[$id] = $res['message'] ?? 'Engine Baileys tidak merespons.';
            $this->dispatch('notify', type: 'error', message: $this->deviceErrors[$id]);
        }
    }

    public function resetQrDevice(string $id, BaileysService $baileys): void
    {
        $this->reconnectDevice($id, $baileys, true);
    }

    public function syncStatus(string $id, BaileysService $baileys): void
    {
        $device = BaileySession::findOrFail($id);
        if (! $this->canManage($device)) {
            $this->dispatch('notify', type: 'error', message: 'Anda tidak memiliki izin memeriksa status device ini.');

            return;
        }

        $res = $baileys->validateSession($id);

        if (! empty($res['status'])) {
            $state = $this->applySessionState($device, $res);
            $label = $state === 'QR' ? 'Menunggu Scan QR' : $state;
            $this->dispatch('notify', type: 'success', message: "Status {$id}: {$label} ({$res['message']}).");
        } else {
            $this->dispatch('notify', type: 'error', message: $res['message'] ?? 'Gagal memeriksa status device.');
        }
    }

    public function deleteDevice(string $id, BaileysService $baileys): void
    {
        $device = BaileySession::findOrFail($id);
        if (! $this->canManage($device)) {
            $this->dispatch('notify', type: 'error', message: 'Anda tidak memiliki izin menghapus device ini.');

            return;
        }

        $baileys->deleteSession($id);
        $device->delete();

        if ($this->zoomQrId === $id) {
            $this->zoomQrId = null;
        }

        $this->dispatch('notify', type: 'success', message: "Device {$id} berhasil dihapus.");
    }

    public function startBaileys(Pm2Service $pm2): void
    {
        $res = $pm2->start();
        $this->dispatch('engine-status-updated');
        $this->dispatch('notify', type: $res['ok'] ? 'success' : 'error', message: $res['message']);
    }

    public function restartBaileys(Pm2Service $pm2): void
    {
        $res = $pm2->restart();
        $this->dispatch('engine-status-updated');
        $this->dispatch('notify', type: $res['ok'] ? 'success' : 'error', message: $res['message']);
    }

    public function killBaileys(Pm2Service $pm2): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $res = $pm2->kill();
        $this->dispatch('engine-status-updated');
        $this->dispatch('notify', type: $res['ok'] ? 'success' : 'error', message: $res['message']);
    }

    public function render(BaileysService $baileys)
    {
        $user = auth()->user();
        $allowed = $this->allowedGroupIds();
        $groups = Group::query()
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
            ->orderBy('nama')
            ->get();

        $engine = $baileys->health();

        $devices = BaileySession::with('grup', 'creator')
            ->when($user && ! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->when($this->groupFilter !== '', fn ($q) => $q->where('group_id', $this->groupFilter))
            ->when($this->statusFilter !== 'all', fn ($q) => $q->where('status', $this->statusFilter))
            ->orderByRaw("FIELD(status, 'Connected', 'Pending', 'Disconnected')")
            ->orderBy('id')
            ->get();

        // Fallback sync: pull QR directly from Baileys ifPending without QR (e.g. if webhook failed)
        if (! empty($engine['online'])) {
            foreach ($devices as $dev) {
                if ($dev->status === 'Pending' && empty($dev->qr)) {
                    $valRes = $baileys->validateSession($dev->id, 2);
                    if (! empty($valRes['status'])) {
                        $this->applySessionState($dev, $valRes);
                    }
                }
            }
        }

        $zoomDevice = $this->zoomQrId ? $devices->firstWhere('id', $this->zoomQrId) : null;
        if ($zoomDevice && $zoomDevice->status === 'Connected') {
            $this->zoomQrId = null;
            $zoomDevice = null;
        }

        return view('livewire.device-manager', [
            'devices' => $devices,
            'groups' => $groups,
            'engine' => $engine,
            'zoomDevice' => $zoomDevice,
        ]);
    }
}
