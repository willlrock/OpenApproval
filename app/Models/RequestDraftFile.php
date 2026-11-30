<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string|null $telegram_file_id
 */
class RequestDraftFile extends Model
{
    protected $fillable = ['request_draft_id', 'name', 'path', 'file_type', 'telegram_file_id'];
}
