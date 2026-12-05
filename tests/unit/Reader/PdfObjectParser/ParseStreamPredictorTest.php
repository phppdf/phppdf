<?php

declare(strict_types=1);

namespace PhpPdf\Reader\PdfObjectParser;

use PhpPdf\Object\PdfArray;
use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Object\PdfName;
use PhpPdf\Object\PdfNull;
use PhpPdf\Object\PdfRawStreamData;
use PhpPdf\Object\PdfStream;
use PhpPdf\Reader\PdfLexer;
use PhpPdf\Reader\PdfObjectParser;
use PhpPdf\Reader\PdfPredictorDecoder;
use PhpPdf\Reader\PdfToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PdfObjectParser::class)]
#[CoversMethod(PdfObjectParser::class, 'parseObject')]
#[UsesClass(PdfArray::class)]
#[UsesClass(PdfDictionary::class)]
#[UsesClass(PdfInteger::class)]
#[UsesClass(PdfName::class)]
#[UsesClass(PdfNull::class)]
#[UsesClass(PdfPredictorDecoder::class)]
#[UsesClass(PdfRawStreamData::class)]
#[UsesClass(PdfStream::class)]
#[UsesClass(PdfLexer::class)]
#[UsesClass(PdfToken::class)]
final class ParseStreamPredictorTest extends TestCase
{
    // Two rows of three bytes, PNG Up predictor: decodes to 10 20 30 15 25 40.
    private const string PREDICTED = "\x02\x0A\x14\x1E\x02\x05\x05\x0A";
    private const string DECODED = "\x0A\x14\x1E\x0F\x19\x28";

    #[Test]
    public function appliesPredictorFromDecodeParmsDictionary(): void
    {
        // Arrange
        $content = self::flateStream('/Filter /FlateDecode /DecodeParms << /Predictor 12 /Columns 3 >>');

        // Act
        $data = self::parseStreamData($content);

        // Assert
        self::assertSame(self::DECODED, $data);
    }

    #[Test]
    public function appliesPredictorFromDecodeParmsArray(): void
    {
        // Arrange
        $content = self::flateStream('/Filter [/FlateDecode] /DecodeParms [<< /Predictor 12 /Columns 3 >>]');

        // Act
        $data = self::parseStreamData($content);

        // Assert
        self::assertSame(self::DECODED, $data);
    }

    #[Test]
    public function skipsPredictorWhenFilterHasNullDecodeParms(): void
    {
        // Arrange
        $content = self::flateStream('/Filter [/FlateDecode] /DecodeParms [null]');

        // Act
        $data = self::parseStreamData($content);

        // Assert
        self::assertSame(self::PREDICTED, $data);
    }

    #[Test]
    public function ignoresDecodeParmsOfOtherFilters(): void
    {
        // Arrange
        $hex = bin2hex(self::PREDICTED) . '>';
        $content = '<< /Length ' . strlen($hex)
            . " /Filter /ASCIIHexDecode /DecodeParms << /Predictor 12 /Columns 3 >> >>\nstream\n"
            . $hex . "\nendstream";

        // Act
        $data = self::parseStreamData($content);

        // Assert
        self::assertSame(self::PREDICTED, $data);
    }

    private static function flateStream(string $filterEntries): string
    {
        $compressed = gzcompress(self::PREDICTED) ?: '';

        return '<< /Length ' . strlen($compressed) . " {$filterEntries} >>\nstream\n"
            . $compressed . "\nendstream";
    }

    private static function parseStreamData(string $content): string
    {
        $stream = (new PdfObjectParser(PdfLexer::fromString($content)))->parseObject();
        self::assertInstanceOf(PdfStream::class, $stream);
        $data = $stream->getData();
        self::assertInstanceOf(PdfRawStreamData::class, $data);

        return $data->getData();
    }
}
