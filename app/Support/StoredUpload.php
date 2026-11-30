<?php

namespace App\Support;

/** Tracks a newly stored file until its database transaction commits. */
final class StoredUpload
{
    public string|false|null $path = null;
}
