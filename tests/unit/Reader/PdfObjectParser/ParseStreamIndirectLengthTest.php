<?php

declare(strict_types=1);

namespace PhpPdf\Reader\PdfObjectParser;

use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfIndirectReference;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Object\PdfName;
use PhpPdf\Object\PdfObjectSource;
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
#[UsesClass(PdfIndirectReference::class)]
#[UsesClass(PdfInteger::class)]
#[UsesClass(PdfName::class)]
#[UsesClass(PdfRawStreamData::class)]
#[UsesClass(PdfReadException::class)]
#[UsesClass(PdfStream::class)]
#[UsesClass(PdfLexer::class)]
#[UsesClass(PdfToken::class)]
final class ParseStreamIndirectLengthTest extends TestCase
{
    // Binary data that ends in an LF byte and contains the 'endstream' keyword.
    private const string DATA = "\x01endstream\x02\n";

    #[Test]
    public function readsExactlyTheResolvedLength(): void
    {
        // Arrange
        $source = $this->createStub(PdfObjectSource::class);
        $source->method('getObject')->willReturn(new PdfInteger(strlen(self::DATA)));

        // Act
        $data = self::parseStreamData($source);

        // Assert
        self::assertSame(self::DATA, $data);
    }

    #[Test]
    public function restoresLexerPositionAfterResolvingLength(): void
    {
        // Arrange
        $lexer = self::lexerForStream();
        $source = $this->createStub(PdfObjectSource::class);
        $source->method('getObject')->willReturnCallback(static function () use ($lexer): PdfInteger {
            $lexer->seekTo(0);

            return new PdfInteger(strlen(self::DATA));
        });

        // Act
        $data = self::parseStreamData($source, $lexer);

        // Assert
        self::assertSame(self::DATA, $data);
    }

    #[Test]
    public function scansForEndstreamWithoutObjectSource(): void
    {
        // Arrange
        $content = "<< /Length 9 0 R >>\nstream\nabc\nendstream";

        // Act
        $data = self::streamData((new PdfObjectParser(PdfLexer::fromString($content)))->parseObject());

        // Assert
        self::assertSame('abc', $data);
    }

    #[Test]
    public function scansForEndstreamWhenLengthCannotBeLoaded(): void
    {
        // Arrange
        $content = "<< /Length 9 0 R >>\nstream\nabc\nendstream";
        $source = $this->createStub(PdfObjectSource::class);
        $source->method('getObject')->willThrowException(PdfReadException::circularReference(9));

        // Act
        $data = self::streamData(self::parser(PdfLexer::fromString($content), $source)->parseObject());

        // Assert
        self::assertSame('abc', $data);
    }

    #[Test]
    public function scansForEndstreamWhenLengthIsNotAnInteger(): void
    {
        // Arrange
        $content = "<< /Length 9 0 R >>\nstream\nabc\nendstream";
        $source = $this->createStub(PdfObjectSource::class);
        $source->method('getObject')->willReturn(new PdfName('NotALength'));

        // Act
        $data = self::streamData(self::parser(PdfLexer::fromString($content), $source)->parseObject());

        // Assert
        self::assertSame('abc', $data);
    }

    #[Test]
    public function scansForEndstreamWhenDirectLengthIsNotAnInteger(): void
    {
        // Arrange
        $content = "<< /Length /NotALength >>\nstream\nabc\nendstream";

        // Act
        $data = self::streamData((new PdfObjectParser(PdfLexer::fromString($content)))->parseObject());

        // Assert
        self::assertSame('abc', $data);
    }

    #[Test]
    public function scanStripsOnlyOneLineFeedBeforeEndstream(): void
    {
        // Arrange
        $content = "<< >>\nstream\nabc\n\nendstream";

        // Act
        $data = self::streamData((new PdfObjectParser(PdfLexer::fromString($content)))->parseObject());

        // Assert
        self::assertSame("abc\n", $data);
    }

    #[Test]
    public function scanStripsOnlyOneCarriageReturnLineFeedBeforeEndstream(): void
    {
        // Arrange
        $content = "<< >>\nstream\nabc\r\r\nendstream";

        // Act
        $data = self::streamData((new PdfObjectParser(PdfLexer::fromString($content)))->parseObject());

        // Assert
        self::assertSame("abc\r", $data);
    }

    #[Test]
    public function scanStripsOnlyOneCarriageReturnBeforeEndstream(): void
    {
        // Arrange
        $content = "<< >>\nstream\nabc\r\rendstream";

        // Act
        $data = self::streamData((new PdfObjectParser(PdfLexer::fromString($content)))->parseObject());

        // Assert
        self::assertSame("abc\r", $data);
    }

    #[Test]
    public function scanKeepsDataWithoutLineEndBeforeEndstream(): void
    {
        // Arrange
        $content = "<< >>\nstream\nabcendstream";

        // Act
        $data = self::streamData((new PdfObjectParser(PdfLexer::fromString($content)))->parseObject());

        // Assert
        self::assertSame('abc', $data);
    }

    private static function lexerForStream(): PdfLexer
    {
        return PdfLexer::fromString("<< /Length 9 0 R >>\nstream\n" . self::DATA . "\nendstream");
    }

    private static function parser(PdfLexer $lexer, PdfObjectSource $source): PdfObjectParser
    {
        return new PdfObjectParser($lexer, null, 0, 0, $source);
    }

    private static function parseStreamData(PdfObjectSource $source, ?PdfLexer $lexer = null): string
    {
        return self::streamData(self::parser($lexer ?? self::lexerForStream(), $source)->parseObject());
    }

    private static function streamData(mixed $stream): string
    {
        self::assertInstanceOf(PdfStream::class, $stream);
        $data = $stream->getData();
        self::assertInstanceOf(PdfRawStreamData::class, $data);

        return $data->getData();
    }
}
