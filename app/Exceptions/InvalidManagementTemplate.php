<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The uploaded Word file is not the issued order/resolution template, or its
 * blue placeholders are still unfilled. Unlike a conversion failure, the user
 * can fix this by editing the file, so the bot and the site say so explicitly.
 */
class InvalidManagementTemplate extends RuntimeException {}
