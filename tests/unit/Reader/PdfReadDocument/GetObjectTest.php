<?php

declare(strict_types=1);

namespace PhpPdf\Reader\PdfReadDocument;

use PhpPdf\Object\PdfArray;
use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfIndirectReference;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Object\PdfName;
use PhpPdf\Object\PdfNull;
use PhpPdf\Object\PdfRawStreamData;
use PhpPdf\Object\PdfStream;
use PhpPdf\Object\PdfVersion;
use PhpPdf\Reader\Exception\PdfReadException;
use PhpPdf\Reader\MinimalPdfFixture;
use PhpPdf\Reader\PdfLexer;
use PhpPdf\Reader\PdfObjectParser;
use PhpPdf\Reader\PdfReadDocument;
use PhpPdf\Reader\PdfToken;
use PhpPdf\Reader\PdfXRefTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PdfReadDocument::class)]
#[CoversMethod(PdfReadDocument::class, 'getObject')]
#[UsesClass(PdfArray::class)]
#[UsesClass(PdfDictionary::class)]
#[UsesClass(PdfIndirectReference::class)]
#[UsesClass(PdfInteger::class)]
#[UsesClass(PdfName::class)]
#[UsesClass(PdfNull::class)]
#[UsesClass(PdfRawStreamData::class)]
#[UsesClass(PdfReadException::class)]
#[UsesClass(PdfStream::class)]
#[UsesClass(PdfLexer::class)]
#[UsesClass(PdfObjectParser::class)]
#[UsesClass(PdfToken::class)]
#[UsesClass(PdfXRefTable::class)]
final class GetObjectTest extends TestCase
{
    use MinimalPdfFixture;

    #[Test]
    public function returnsObjectForKnownReference(): void
    {
        // Arrange
        $document = self::createMinimalDocument();

        // Act — object 1 is the Catalog
        $obj = $document->getObject(new PdfIndirectReference(1, 0));

        // Assert
        self::assertInstanceOf(PdfDictionary::class, $obj);
    }

    #[Test]
    public function returnsNullObjectForUnknownReference(): void
    {
        // Arrange
        $document = self::createMinimalDocument();

        // Act — object 999 does not exist
        $obj = $document->getObject(new PdfIndirectReference(999, 0));

        // Assert
        self::assertInstanceOf(PdfNull::class, $obj);
    }

    #[Test]
    public function cachesPreviouslyLoadedObject(): void
    {
        // Arrange
        $document = self::createMinimalDocument();
        $ref = new PdfIndirectReference(1, 0);

        // Act — load twice
        $first = $document->getObject($ref);
        $second = $document->getObject($ref);

        // Assert — same instance returned from cache
        self::assertSame($first, $second);
    }

    #[Test]
    public function resolvesIndirectStreamLength(): void
    {
        // Arrange
        // The data ends in an LF byte, which the endstream scan used to strip.
        $data = "AB\n";
        $document = self::documentWithObjects([
            4 => "<< /Length 5 0 R >>\nstream\n{$data}\nendstream",
            5 => (string) strlen($data),
        ]);

        // Act
        $stream = $document->getObject(new PdfIndirectReference(4, 0));

        // Assert
        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertEquals(new PdfRawStreamData($data), $stream->getData());
    }

    #[Test]
    public function streamLengthReferringToItsOwnObjectFallsBackToScan(): void
    {
        // Arrange
        $document = self::documentWithObjects([
            4 => "<< /Length 4 0 R >>\nstream\nAB\nendstream",
        ]);

        // Act
        $stream = $document->getObject(new PdfIndirectReference(4, 0));

        // Assert
        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertEquals(new PdfRawStreamData('AB'), $stream->getData());
    }

    #[Test]
    public function resolveObjectPassesThroughNonReference(): void
    {
        // Arrange
        $document = self::createMinimalDocument();
        $dict = new PdfDictionary([]);

        // Act
        $resolved = $document->resolveObject($dict);

        // Assert
        self::assertSame($dict, $resolved);
    }

    /**
     * Builds a document whose objects 1 to 3 form the minimal page tree,
     * followed by the given extra objects.
     *
     * @param array<int, string> $extraObjects object bodies keyed by object number
     */
    private static function documentWithObjects(array $extraObjects): PdfReadDocument
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>',
        ] + $extraObjects;

        $content = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($content);
            $content .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($content);
        $size = max(array_keys($objects)) + 1;
        $content .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($number = 1; $number < $size; $number++) {
            $content .= sprintf("%010d 00000 n \n", $offsets[$number]);
        }
        $content .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        $lexer = PdfLexer::fromString($content);
        $startXRef = $lexer->findStartXRef();
        [$xref, $trailer] = (new PdfXRefTable($lexer))->parse($startXRef);

        return new PdfReadDocument($lexer, $xref, $trailer, PdfVersion::PDF_1_4, null, $startXRef);
    }
}
