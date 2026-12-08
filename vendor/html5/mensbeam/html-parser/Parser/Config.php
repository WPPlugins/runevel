<?php
/** @license MIT
 * Copyright 2017 , Dustin Wilson, J. King et al.
 * See LICENSE and AUTHORS files for details */

declare(strict_types=1);
namespace Runevel\Vendor\Html5\MensBeam\HTML\Parser;

class Config {
    /** @var string|null The class to use for the resultant document object. This class must derive from \DOMDocument and may not require any constructor parameters */
    public $documentClass = null;
    /** @var string|null The fallback encoding used when no encoding is provided or can be detected for the document. See https://html.spec.whatwg.org/multipage/parsing.html#determining-the-character-encoding:implementation-defined for guidance */
    public $encodingFallback = null;
    /** @var int|null The number of bytes to examine during encoding pre-scan. 1024 is the default and recommended value */
    public $encodingPrescanBytes = null;
    /** @var bool|null Whether parse errors should be recorded. Recording parse errors incurs a performance penalty. */
    public $errorCollection = null;
    /** @var bool|null Whether to use the HTML namespace rather than the null namespace for HTML elements. Using the HTML namespace is the correct behaviour, but this has performance and compatibility implications for PHP */
    public $htmlNamespace = null;
    /** @var bool|null This option is obsolete. Historically it would control whether processing instructions were retained rather than transformed into comments, but the specification was changed to always retain processing instructions in 2026 */
    public $processingInstructions = null;
}
