<?php

declare(strict_types=1);

namespace Countersign\Exceptions;

/**
 * The reviewer may not sign or reject this request. The message is safe to show them.
 */
class ReviewNotAllowed extends CountersignException {}
