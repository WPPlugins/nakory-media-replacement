<?php
// Bundled copy of enshrined/svg-sanitize 1.1.1 (GPL-2.0-or-later); only the namespace is changed.

namespace Nakory\MediaReplacement\Vendor\SvgSanitize\Exceptions;

/**
 * Thrown internally when a PCRE call fails (for example by hitting the backtrack
 * or recursion limit). `Sanitizer::sanitize()` catches it and returns `false`, so
 * a failed regex can never let half-cleaned output through.
 */
class RegexException extends \RuntimeException
{
}
