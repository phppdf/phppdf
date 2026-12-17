<?php

declare(strict_types=1);

namespace PhpPdf\Reader\PdfObjectParser;

use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Object\PdfName;
use PhpPdf\Object\PdfRawStreamData;
use PhpPdf\Object\PdfStream;
use PhpPdf\Reader\Exception\PdfReadException;
use PhpPdf\Reader\PdfLexer;
use PhpPdf\Reader\PdfObjectParser;
use PhpPdf\Reader\PdfToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PdfObjectParser::class)]
#[CoversMethod(PdfObjectParser::class, 'parseObject')]
#[UsesClass(PdfDictionary::class)]
#[UsesClass(PdfInteger::class)]
#[UsesClass(PdfName::class)]
#[UsesClass(PdfRawStreamData::class)]
#[UsesClass(PdfReadException::class)]
#[UsesClass(PdfStream::class)]
#[UsesClass(PdfLexer::class)]
#[UsesClass(PdfToken::class)]
final class ParseStreamFlateRecoveryTest extends TestCase
{
    private const string PLAIN = 'BT /F1 12 Tf 72 712 Td (Hello, world) Tj ET';

    #[Test]
    public function decodesStreamWithWrongChecksum(): void
    {
        // Arrange
        $compressed = substr(self::zlib(self::PLAIN), 0, -4) . "\x00\x00\x00\x00";

        // Act
        $decoded = self::parseFlateStream($compressed);

        // Assert
        self::assertSame(self::PLAIN, $decoded);
    }

    #[Test]
    public function decodesStreamWithMissingChecksum(): void
    {
        // Arrange
        $compressed = substr(self::zlib(self::PLAIN), 0, -4);

        // Act
        $decoded = self::parseFlateStream($compressed);

        // Assert
        self::assertSame(self::PLAIN, $decoded);
    }

    #[Test]
    public function decodesStreamWithoutZlibHeader(): void
    {
        // Arrange
        $compressed = gzdeflate(self::PLAIN) ?: '';

        // Act
        $decoded = self::parseFlateStream($compressed);

        // Assert
        self::assertSame(self::PLAIN, $decoded);
    }

    #[Test]
    public function keepsOutputOfTruncatedStream(): void
    {
        // Arrange
        $plain = str_repeat(self::PLAIN . "\n", 200);
        $compressed = self::zlib($plain);
        $truncated = substr($compressed, 0, intdiv(strlen($compressed), 2));

        // Act
        $decoded = self::parseFlateStream($truncated);

        // Assert
        self::assertNotSame('', $decoded);
        self::assertSame(substr($plain, 0, strlen($decoded)), $decoded);
    }

    #[Test]
    public function keepsOutputBeforeCorruptData(): void
    {
        // Arrange
        // Incompressible data, so the valid part spans more than one inflate chunk.
        $plain = '';
        for ($i = 0; $i < 1000; $i++) {
            $plain .= hash('sha256', (string) $i, true);
        }
        $context = deflate_init(ZLIB_ENCODING_RAW);
        self::assertNotFalse($context);
        $valid = deflate_add($context, $plain, ZLIB_SYNC_FLUSH);
        // 0xFF starts a final block with the reserved (invalid) block type.
        $compressed = "\x78\x9C" . $valid . "\xFF\xFF\xFF\xFF";

        // Act
        $decoded = self::parseFlateStream($compressed);

        // Assert
        self::assertNotSame('', $decoded);
        self::assertSame(substr($plain, 0, strlen($decoded)), $decoded);
    }

    #[Test]
    public function decodesEmptyStreamWithoutDeflateBlock(): void
    {
        // Arrange
        // A zlib header followed directly by the Adler-32 of an empty string.
        $compressed = "\x78\x9C\x00\x00\x00\x01";

        // Act
        $decoded = self::parseFlateStream($compressed);

        // Assert
        self::assertSame('', $decoded);
    }

    #[Test]
    public function decodesEmptyStreamWithMissingChecksum(): void
    {
        // Arrange
        $compressed = substr(self::zlib(''), 0, -4);

        // Act
        $decoded = self::parseFlateStream($compressed);

        // Assert
        self::assertSame('', $decoded);
    }

    #[Test]
    public function throwsOnMissingDeflateBlockWithOtherChecksum(): void
    {
        // Arrange
        $compressed = "\x78\x9C\x00\x00\x00\x02";

        // Assert
        $this->expectException(PdfReadException::class);

        // Act
        self::parseFlateStream($compressed);
    }

    #[Test]
    public function throwsWhenNothingCanBeDecoded(): void
    {
        // Arrange
        $compressed = "\xFF\xFF\xFF\xFF";

        // Assert
        $this->expectException(PdfReadException::class);

        // Act
        self::parseFlateStream($compressed);
    }

    #[Test]
    public function throwsOnSingleByteStream(): void
    {
        // Arrange
        $compressed = "\x78";

        // Assert
        $this->expectException(PdfReadException::class);

        // Act
        self::parseFlateStream($compressed);
    }

    private static function zlib(string $plain): string
    {
        return gzcompress($plain) ?: '';
    }

    private static function parseFlateStream(string $compressed): string
    {
        $content = '<< /Length ' . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n"
            . $compressed . "\nendstream";

        $stream = (new PdfObjectParser(PdfLexer::fromString($content)))->parseObject();
        self::assertInstanceOf(PdfStream::class, $stream);
        $data = $stream->getData();
        self::assertInstanceOf(PdfRawStreamData::class, $data);

        return $data->getData();
    }
}
