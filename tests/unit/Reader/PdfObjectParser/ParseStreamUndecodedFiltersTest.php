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
final class ParseStreamUndecodedFiltersTest extends TestCase
{
    // The start of a JPEG file: DCTDecode data the parser does not decode.
    private const string JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00";

    #[Test]
    public function keepsBytesOfUndecodedFilter(): void
    {
        // Arrange
        $content = self::stream('/Filter /DCTDecode', self::JPEG);

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(new PdfRawStreamData(self::JPEG), $stream->getData());
    }

    #[Test]
    public function keepsUndecodedFilterInDictionary(): void
    {
        // Arrange
        $content = self::stream('/Subtype /Image /Filter /DCTDecode', self::JPEG);

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(
            new PdfDictionary(['Subtype' => new PdfName('Image'), 'Filter' => new PdfName('DCTDecode')]),
            $stream->getDictionary(),
        );
    }

    #[Test]
    public function keepsDecodeParmsOfUndecodedFilter(): void
    {
        // Arrange
        $content = self::stream('/Filter /CCITTFaxDecode /DecodeParms << /K -1 /Columns 8 >>', "\x00\x01");

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(
            new PdfDictionary([
                'Filter' => new PdfName('CCITTFaxDecode'),
                'DecodeParms' => new PdfDictionary(['K' => new PdfInteger(-1), 'Columns' => new PdfInteger(8)]),
            ]),
            $stream->getDictionary(),
        );
    }

    #[Test]
    public function decodesSupportedFiltersBeforeUndecodedOne(): void
    {
        // Arrange
        $content = self::stream('/Filter [/FlateDecode /DCTDecode] /DecodeParms [null null]', self::zlib(self::JPEG));

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(new PdfRawStreamData(self::JPEG), $stream->getData());
        self::assertEquals(new PdfDictionary(['Filter' => new PdfName('DCTDecode')]), $stream->getDictionary());
    }

    #[Test]
    public function keepsEveryFilterFromTheFirstUndecodedOne(): void
    {
        // Arrange
        $content = self::stream(
            '/Filter [/FlateDecode /LZWDecode /ASCIIHexDecode] /DecodeParms [null << /EarlyChange 0 >>]',
            self::zlib('lzw data'),
        );

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(new PdfRawStreamData('lzw data'), $stream->getData());
        self::assertEquals(
            new PdfDictionary([
                'Filter' => new PdfArray([new PdfName('LZWDecode'), new PdfName('ASCIIHexDecode')]),
                'DecodeParms' => new PdfArray([
                    new PdfDictionary(['EarlyChange' => new PdfInteger(0)]),
                    new PdfNull(),
                ]),
            ]),
            $stream->getDictionary(),
        );
    }

    #[Test]
    public function keepsFilterArrayWithoutDecodeParms(): void
    {
        // Arrange
        $content = self::stream('/Filter [/LZWDecode /RunLengthDecode]', 'data');

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(
            new PdfDictionary(['Filter' => new PdfArray([new PdfName('LZWDecode'), new PdfName('RunLengthDecode')])]),
            $stream->getDictionary(),
        );
    }

    #[Test]
    public function keepsFilterThatIsNotAName(): void
    {
        // Arrange
        $content = self::stream('/Filter 5', 'data');

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(new PdfDictionary(['Filter' => new PdfInteger(5)]), $stream->getDictionary());
    }

    #[Test]
    public function removesFiltersThatWereAllDecoded(): void
    {
        // Arrange
        $content = self::stream('/Type /XObject /Filter /FlateDecode /DecodeParms << /Predictor 1 >>', self::zlib('x'));

        // Act
        $stream = self::parse($content);

        // Assert
        self::assertEquals(new PdfDictionary(['Type' => new PdfName('XObject')]), $stream->getDictionary());
    }

    private static function zlib(string $data): string
    {
        return gzcompress($data) ?: '';
    }

    private static function stream(string $entries, string $data): string
    {
        return '<< /Length ' . strlen($data) . " {$entries} >>\nstream\n" . $data . "\nendstream";
    }

    private static function parse(string $content): PdfStream
    {
        $stream = (new PdfObjectParser(PdfLexer::fromString($content)))->parseObject();
        self::assertInstanceOf(PdfStream::class, $stream);

        return $stream;
    }
}
