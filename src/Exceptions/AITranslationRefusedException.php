<?php

declare(strict_types=1);

namespace Capell\TranslationManager\Exceptions;

use RuntimeException;

/** The AI service did not translate. The message says why, and is shown to the person who asked. */
final class AITranslationRefusedException extends RuntimeException {}
