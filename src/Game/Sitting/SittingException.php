<?php

declare(strict_types=1);

namespace App\Game\Sitting;

/**
 * A refused sitting action. The message is the translation key (`sit_err_*`) of the reason, shown to the player.
 */
final class SittingException extends \RuntimeException {}
