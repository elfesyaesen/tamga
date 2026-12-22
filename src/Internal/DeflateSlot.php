<?php

declare(strict_types=1);

namespace Tamga\Internal;

use Tamga\XlsxSheet;

/**
 * Lets only one sheet of a workbook hold a deflate context at a time.
 *
 * A zlib context takes about 256 KB, so a workbook with hundreds of sheets
 * must not keep one per sheet. When a sheet needs a context, the sheet that
 * holds one ends its deflate stream (sync flush) and frees it; it starts a
 * new stream when it needs one again. Joined streams decompress as one.
 *
 * @internal
 */
final class DeflateSlot
{
    private ?XlsxSheet $holder = null;

    public function take(XlsxSheet $sheet): void
    {
        if ($this->holder !== null && $this->holder !== $sheet) {
            $this->holder->releaseDeflate();
        }

        $this->holder = $sheet;
    }

    public function free(XlsxSheet $sheet): void
    {
        if ($this->holder === $sheet) {
            $this->holder = null;
        }
    }
}
