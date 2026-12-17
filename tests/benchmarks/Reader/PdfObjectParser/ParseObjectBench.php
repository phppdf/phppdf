<?php

declare(strict_types=1);

namespace PhpPdf\Reader\PdfObjectParser;

use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Subject;
use PhpPdf\Reader\PdfLexer;
use PhpPdf\Reader\PdfObjectParser;

/**
 * Benchmarks for {@see PdfObjectParser::parseObject()} on FlateDecode streams.
 *
 * Covers an intact stream, a damaged one that needs the recovery path, and an
 * empty one without a deflate block.
 */
#[BeforeMethods('setUp')]
#[Iterations(5)]
#[Revs(100)]
final class ParseObjectBench
{
    private string $intactStream;
    private string $damagedStream;
    private string $emptyStream;

    public function setUp(): void
    {
        $compressed = gzcompress(str_repeat("BT /F1 12 Tf 72 712 Td (Hello) Tj ET\n", 1000)) ?: '';

        $this->intactStream = self::stream($compressed);
        $this->damagedStream = self::stream(substr($compressed, 0, -4));
        $this->emptyStream = self::stream("\x78\x9C\x00\x00\x00\x01");
    }

    #[Subject]
    public function benchParseIntactStream(): void
    {
        (new PdfObjectParser(PdfLexer::fromString($this->intactStream)))->parseObject();
    }

    #[Subject]
    public function benchParseDamagedStream(): void
    {
        (new PdfObjectParser(PdfLexer::fromString($this->damagedStream)))->parseObject();
    }

    #[Subject]
    public function benchParseEmptyStream(): void
    {
        (new PdfObjectParser(PdfLexer::fromString($this->emptyStream)))->parseObject();
    }

    private static function stream(string $compressed): string
    {
        return '<< /Length ' . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n"
            . $compressed . "\nendstream";
    }
}
