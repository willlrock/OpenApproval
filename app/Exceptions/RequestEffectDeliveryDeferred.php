<?php

namespace App\Exceptions;

use RuntimeException;

/** Continue a checkpointed delivery in another queue run before worker timeout. */
class RequestEffectDeliveryDeferred extends RuntimeException {}
