<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

use InvalidArgumentException;

/**
 * The request asks for something the configured model does not accept - a size, a count or a
 * format outside its `ImageConstraints`, or an empty prompt. Raised before anything is sent, so
 * nothing is spent. A consumer that builds its form from `constraints()` does not see it.
 */
class InvalidImageRequestException extends InvalidArgumentException {}
