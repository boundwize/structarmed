<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Util;

use function preg_match;

use const PREG_OFFSET_CAPTURE;

final class InlineHtmlOpeningTagMatcher
{
    private const INVALID_TAG_PATTERN = '/<\?(?!(?:php|xml|xml-stylesheet|xml-model)(?:\s|$|\?>)|=)/';

    public static function invalidInlineHtmlTagOffset(string $text, int $offset = 0): ?int
    {
        if (preg_match(self::INVALID_TAG_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE, $offset) !== 1) {
            return null;
        }

        /**
         * @var non-negative-int $tagOffset
         */
        $tagOffset = $matches[0][1];

        return $tagOffset;
    }
}
