<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'is_group' => 'boolean',
        'sent' => 'integer',
        'retry_history' => 'array',
    ];

    public function app(): BelongsTo
    {
        return $this->belongsTo(Token::class, 'token', 'token');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(BaileySession::class, 'sessionId', 'id');
    }

    /**
     * Determine whether the target is a WhatsApp group.
     */
    public function getIsGroupTargetAttribute(): bool
    {
        $num = trim((string) $this->number);
        if (
            $num === '' ||
            $num === 'status@broadcast' ||
            str_ends_with($num, '@broadcast') ||
            str_ends_with($num, '@newsletter')
        ) {
            return false;
        }

        if ($this->is_group) {
            return true;
        }

        return str_ends_with($num, '@g.us');
    }

    /**
     * Get clean formatted display target for UI.
     */
    public function getFormattedTargetAttribute(): string
    {
        $num = trim((string) $this->number);
        if ($num === '') {
            return '-';
        }

        if ($this->is_group_target) {
            return $this->name ? "{$this->name} ({$num})" : $num;
        }

        if (str_ends_with($num, '@lid')) {
            return $num;
        }

        if ($num[0] === '+') {
            return $num;
        }

        return '+62' . $num;
    }

    /**
     * Get accessible public URL for the stored media file.
     */
    public function getMediaUrlAttribute(): ?string
    {
        if (empty($this->media_path)) {
            return null;
        }

        return asset('storage/' . $this->media_path);
    }

    /**
     * Determine whether the message has attached media.
     */
    public function getHasMediaAttribute(): bool
    {
        return !empty($this->media_path);
    }

    /**
     * Determine whether the media is an image.
     */
    public function getIsImageMediaAttribute(): bool
    {
        return $this->media_type === 'image';
    }

    /**
     * Determine whether the message has recorded retry/failover attempts.
     */
    public function getHasRetryHistoryAttribute(): bool
    {
        return is_array($this->retry_history) && count($this->retry_history) > 0;
    }

    /**
     * Get total recorded attempt count for the message.
     */
    public function getRetryCountAttribute(): int
    {
        return is_array($this->retry_history) ? count($this->retry_history) : 0;
    }

    /**
     * Determine whether the message succeeded via fallback to another device in the same group.
     */
    public function getWasReroutedAttribute(): bool
    {
        if (! is_array($this->retry_history)) {
            return false;
        }

        foreach ($this->retry_history as $entry) {
            if (! empty($entry['is_fallback']) && ($entry['status'] ?? '') === 'success') {
                return true;
            }
        }

        return false;
    }
}
