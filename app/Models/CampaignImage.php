<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class CampaignImage extends Model
{
    public $timestamps = false;

    protected $fillable = ['campaign_id', 'path'];

    protected $appends = ['url'];

    public function getUrlAttribute(): string
    {
        return str_starts_with($this->path, 'http://') || str_starts_with($this->path, 'https://')
            ? $this->path
            : Storage::disk('public')->url($this->path);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }
}
