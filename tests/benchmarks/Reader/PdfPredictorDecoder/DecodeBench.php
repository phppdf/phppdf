<?php

declare(strict_types=1);

namespace PhpPdf\Reader\PdfPredictorDecoder;

use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Subject;
use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Reader\PdfPredictorDecoder;

/**
 * Benchmarks for {@see PdfPredictorDecoder::decode()}.
 *
 * Covers a typical cross-reference stream (PNG Up, 1000 entries of 7 bytes),
 * a 512x512 RGB image with PNG Paeth rows, and the same image with the
 * TIFF predictor.
 */
#[BeforeMethods('setUp')]
#[Iterations(5)]
#[Revs(10)]
final class DecodeBench
{
    private PdfPredictorDecoder $decoder;
    private string $xrefData;
    private PdfDictionary $xrefParms;
    private string $pngImageData;
    private string $tiffImageData;
    private PdfDictionary $pngImageParms;
    private PdfDictionary $tiffImageParms;

    public function setUp(): void
    {
        $this->decoder = new PdfPredictorDecoder();

        $this->xrefData = str_repeat("\x02" . random_bytes(7), 1000);
        $this->xrefParms = self::parms(12, 1, 7);

        $rowLength = 512 * 3;
        $this->pngImageData = str_repeat("\x04" . random_bytes($rowLength), 512);
        $this->pngImageParms = self::parms(14, 3, 512);
        $this->tiffImageData = random_bytes($rowLength * 512);
        $this->tiffImageParms = self::parms(2, 3, 512);
    }

    #[Subject]
    public function benchDecodeXRefStream(): void
    {
        $this->decoder->decode($this->xrefData, $this->xrefParms);
    }

    #[Subject]
    public function benchDecodePngPaethImage(): void
    {
        $this->decoder->decode($this->pngImageData, $this->pngImageParms);
    }

    #[Subject]
    public function benchDecodeTiffImage(): void
    {
        $this->decoder->decode($this->tiffImageData, $this->tiffImageParms);
    }

    private static function parms(int $predictor, int $colors, int $columns): PdfDictionary
    {
        return new PdfDictionary([
            'Predictor' => new PdfInteger($predictor),
            'Colors' => new PdfInteger($colors),
            'Columns' => new PdfInteger($columns),
        ]);
    }
}
