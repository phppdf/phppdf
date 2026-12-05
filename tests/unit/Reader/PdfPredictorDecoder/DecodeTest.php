<?php

declare(strict_types=1);

namespace PhpPdf\Reader\PdfPredictorDecoder;

use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Reader\Exception\PdfReadException;
use PhpPdf\Reader\PdfPredictorDecoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PdfPredictorDecoder::class)]
#[CoversMethod(PdfPredictorDecoder::class, 'decode')]
#[UsesClass(PdfDictionary::class)]
#[UsesClass(PdfInteger::class)]
#[UsesClass(PdfReadException::class)]
final class DecodeTest extends TestCase
{
    #[Test]
    public function returnsDataUnchangedWithoutPredictor(): void
    {
        // Arrange
        $data = self::bytes(1, 2, 3);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms([]));

        // Assert
        self::assertSame($data, $decoded);
    }

    #[Test]
    public function returnsDataUnchangedForUndefinedPredictor(): void
    {
        // Arrange
        $data = self::bytes(1, 2, 3);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 3]));

        // Assert
        self::assertSame($data, $decoded);
    }

    #[Test]
    public function returnsDataUnchangedForUnsupportedBitsPerComponent(): void
    {
        // Arrange
        $data = self::bytes(1, 2, 3);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode(
            $data,
            self::parms(['Predictor' => 12, 'BitsPerComponent' => 3]),
        );

        // Assert
        self::assertSame($data, $decoded);
    }

    #[Test]
    public function decodesPngNoneRows(): void
    {
        // Arrange
        $data = self::bytes(0, 10, 20, 30);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 10, 'Columns' => 3]));

        // Assert
        self::assertSame(self::bytes(10, 20, 30), $decoded);
    }

    #[Test]
    public function decodesPngSubRowsWithWrapAround(): void
    {
        // Arrange
        $data = self::bytes(1, 200, 100, 10);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 11, 'Columns' => 3]));

        // Assert
        self::assertSame(self::bytes(200, 44, 54), $decoded);
    }

    #[Test]
    public function decodesPngSubRowsWithMultipleColors(): void
    {
        // Arrange — RGB: each byte is predicted from the same component of the previous pixel
        $data = self::bytes(1, 1, 2, 3, 4, 5, 6);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode(
            $data,
            self::parms(['Predictor' => 11, 'Colors' => 3, 'Columns' => 2]),
        );

        // Assert
        self::assertSame(self::bytes(1, 2, 3, 5, 7, 9), $decoded);
    }

    #[Test]
    public function decodesPngUpRows(): void
    {
        // Arrange — the usual cross-reference stream setup: /Predictor 12 /Columns n
        $data = self::bytes(2, 10, 20, 30, 2, 5, 5, 10);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 12, 'Columns' => 3]));

        // Assert
        self::assertSame(self::bytes(10, 20, 30, 15, 25, 40), $decoded);
    }

    #[Test]
    public function decodesPngAverageRows(): void
    {
        // Arrange
        $data = self::bytes(0, 10, 20, 30, 3, 10, 8, 13);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 13, 'Columns' => 3]));

        // Assert
        self::assertSame(self::bytes(10, 20, 30, 15, 25, 40), $decoded);
    }

    #[Test]
    public function decodesPngPaethRowsUsingLeftUpAndUpperLeft(): void
    {
        // Arrange — the second row picks left, left, up and upper left in turn
        $data = self::bytes(0, 0, 0, 15, 20, 4, 10, 2, 251, 35);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 14, 'Columns' => 4]));

        // Assert
        self::assertSame(self::bytes(0, 0, 15, 20, 10, 12, 10, 50), $decoded);
    }

    #[Test]
    public function decodesTruncatedLastPngRow(): void
    {
        // Arrange
        $data = self::bytes(2, 10, 20, 30, 2, 5);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 12, 'Columns' => 3]));

        // Assert
        self::assertSame(self::bytes(10, 20, 30, 15), $decoded);
    }

    #[Test]
    public function throwsOnUnknownPngFilterType(): void
    {
        // Arrange
        $data = self::bytes(5, 10, 20, 30);

        // Assert
        $this->expectException(PdfReadException::class);

        // Act
        (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 12, 'Columns' => 3]));
    }

    #[Test]
    public function decodesTiffRowsWithEightBitComponents(): void
    {
        // Arrange — two rows: prediction restarts at the start of each row
        $data = self::bytes(10, 5, 5, 1, 1, 1);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode($data, self::parms(['Predictor' => 2, 'Columns' => 3]));

        // Assert
        self::assertSame(self::bytes(10, 15, 20, 1, 2, 3), $decoded);
    }

    #[Test]
    public function decodesTiffRowsWithMultipleColors(): void
    {
        // Arrange
        $data = self::bytes(10, 20, 30, 1, 2, 3);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode(
            $data,
            self::parms(['Predictor' => 2, 'Colors' => 3, 'Columns' => 2]),
        );

        // Assert
        self::assertSame(self::bytes(10, 20, 30, 11, 22, 33), $decoded);
    }

    #[Test]
    public function decodesTiffRowsWithSixteenBitComponents(): void
    {
        // Arrange — 0x0100 + 0x00FF and 0xFFFF + 0x0002 (wraps around)
        $data = self::bytes(0x01, 0x00, 0x00, 0xFF, 0xFF, 0xFF, 0x00, 0x02);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode(
            $data,
            self::parms(['Predictor' => 2, 'BitsPerComponent' => 16, 'Columns' => 2]),
        );

        // Assert
        self::assertSame(self::bytes(0x01, 0x00, 0x01, 0xFF, 0xFF, 0xFF, 0x00, 0x01), $decoded);
    }

    #[Test]
    public function decodesTiffRowsWithFourBitComponents(): void
    {
        // Arrange — samples 1, 2, 3, 15 decode to 1, 3, 6, 5 (21 wraps around)
        $data = self::bytes(0x12, 0x3F);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode(
            $data,
            self::parms(['Predictor' => 2, 'BitsPerComponent' => 4, 'Columns' => 4]),
        );

        // Assert
        self::assertSame(self::bytes(0x13, 0x65), $decoded);
    }

    #[Test]
    public function decodesTiffRowsWithOneBitComponents(): void
    {
        // Arrange — a single set bit followed by zero differences fills the row
        $data = self::bytes(0b10000000);

        // Act
        $decoded = (new PdfPredictorDecoder())->decode(
            $data,
            self::parms(['Predictor' => 2, 'BitsPerComponent' => 1, 'Columns' => 8]),
        );

        // Assert
        self::assertSame(self::bytes(0b11111111), $decoded);
    }

    private static function bytes(int ...$bytes): string
    {
        return pack('C*', ...$bytes);
    }

    /** @param array<string, int> $entries */
    private static function parms(array $entries): PdfDictionary
    {
        return new PdfDictionary(array_map(static fn (int $value) => new PdfInteger($value), $entries));
    }
}
