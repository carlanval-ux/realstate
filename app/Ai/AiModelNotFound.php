<?php

declare(strict_types=1);

namespace App\Ai;

/** The provider does not offer the model (HTTP 404, e.g. withdrawn from the free tier): the alternatives may still answer. */
final class AiModelNotFound extends AiUnavailable {}
