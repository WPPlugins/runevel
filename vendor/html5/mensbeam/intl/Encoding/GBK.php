<?php
/** @license MIT
 * Copyright 2018 J. King et al.
 * See LICENSE and AUTHORS files for details */

declare(strict_types=1);
namespace Runevel\Vendor\Html5\MensBeam\Intl\Encoding;

class GBK extends GBCommon {
    protected const GBK = true;
    public const NAME = "GBK";
    public const LABELS = [
        "chinese",
        "csgb2312",
        "csiso58gb231280",
        "gb2312",
        "gb_2312",
        "gb_2312-80",
        "gbk",
        "iso-ir-58",
        "x-gbk",
    ];
}
