<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property bool $revision_files_initialized
 * @property \Illuminate\Support\Carbon|null $expiration_warning_delivered_at
 */
class RequestDraft extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'user_id', 'payload', 'version', 'submitted_request_id', 'source_request_id', 'is_revision', 'source_revision', 'management_preview_path', 'preview_version', 'revision_files_initialized'];

    protected $casts = ['expiration_warning_delivered_at' => 'datetime', 'revision_files_initialized' => 'boolean', 'payload' => 'array', 'version' => 'integer', 'is_revision' => 'boolean', 'source_revision' => 'integer', 'preview_version' => 'integer'];

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<RequestDraftFile, $this> */
    public function files(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RequestDraftFile::class);
    }
}
