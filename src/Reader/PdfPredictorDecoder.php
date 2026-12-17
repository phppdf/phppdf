<?php

declare(strict_types=1);

namespace PhpPdf\Reader;

use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Reader\Exception\PdfReadException;

/**
 * Reverses the predictor a FlateDecode stream may apply before compression,
 * as described by its /DecodeParms (ISO 32000-1, 7.4.4.4).
 *
 * Cross-reference streams and object streams almost always use a PNG
 * predictor, and many images do too.
 *
 * @internal Applied by PdfObjectParser; not part of the public API.
 */
final class PdfPredictorDecoder
{
    private const array SUPPORTED_BITS_PER_COMPONENT = [1, 2, 4, 8, 16];

    public function decode(string $data, PdfDictionary $parms): string
    {
        $predictor = $this->getInteger($parms, 'Predictor', 1);
        $colors = max(1, $this->getInteger($parms, 'Colors', 1));
        $bitsPerComponent = $this->getInteger($parms, 'BitsPerComponent', 8);
        $columns = max(1, $this->getInteger($parms, 'Columns', 1));

        if (!in_array($bitsPerComponent, self::SUPPORTED_BITS_PER_COMPONENT, true)) {
            return $data;
        }

        $bitsPerPixel = $colors * $bitsPerComponent;
        $rowLength = intdiv($bitsPerPixel * $columns + 7, 8);

        if ($predictor === 2) {
            return $this->decodeTiff($data, $rowLength, $colors, $bitsPerComponent);
        }

        if ($predictor >= 10) {
            return $this->decodePng($data, $rowLength, intdiv($bitsPerPixel + 7, 8));
        }

        // 1 means no prediction; other values are not defined by the spec.
        return $data;
    }

    /**
     * PNG predictors (10 to 15): every row starts with a byte that names the
     * PNG filter type used for that row.
     */
    private function decodePng(string $data, int $rowLength, int $bytesPerPixel): string
    {
        $output = '';
        $previous = array_fill(0, $rowLength, 0);

        for ($offset = 0, $length = strlen($data); $offset < $length; $offset += $rowLength + 1) {
            $row = $this->unpackBytes(substr($data, $offset + 1, $rowLength));
            $row = $this->decodePngRow(ord($data[$offset]), $row, $previous, $bytesPerPixel);

            $output .= pack('C*', ...$row);
            $previous = $row + $previous;
        }

        return $output;
    }

    /**
     * Each filter type has its own loop: this runs once per byte of an image,
     * so it avoids per-byte branching and method calls.
     *
     * @param array<int, int> $row
     * @param array<int, int> $previous the decoded row above
     * @return array<int, int>
     */
    private function decodePngRow(int $filterType, array $row, array $previous, int $bytesPerPixel): array
    {
        $count = count($row);

        switch ($filterType) {
            case 0: // None
                return $row;

            case 1: // Sub
                for ($i = $bytesPerPixel; $i < $count; $i++) {
                    $row[$i] = ($row[$i] + $row[$i - $bytesPerPixel]) & 0xFF;
                }
                return $row;

            case 2: // Up
                for ($i = 0; $i < $count; $i++) {
                    $row[$i] = ($row[$i] + $previous[$i]) & 0xFF;
                }
                return $row;

            case 3: // Average
                for ($i = 0; $i < $count; $i++) {
                    $left = $i >= $bytesPerPixel ? $row[$i - $bytesPerPixel] : 0;
                    $row[$i] = ($row[$i] + (($left + $previous[$i]) >> 1)) & 0xFF;
                }
                return $row;

            case 4: // Paeth: left and upper left are 0 for the first pixel, so it predicts up.
                for ($i = 0; $i < $count && $i < $bytesPerPixel; $i++) {
                    $row[$i] = ($row[$i] + $previous[$i]) & 0xFF;
                }
                for ($i = $bytesPerPixel; $i < $count; $i++) {
                    $left = $row[$i - $bytesPerPixel];
                    $up = $previous[$i];
                    $upLeft = $previous[$i - $bytesPerPixel];
                    $estimate = $left + $up - $upLeft;
                    $distanceLeft = abs($estimate - $left);
                    $distanceUp = abs($estimate - $up);
                    $distanceUpLeft = abs($estimate - $upLeft);

                    if ($distanceLeft <= $distanceUp && $distanceLeft <= $distanceUpLeft) {
                        $prediction = $left;
                    } elseif ($distanceUp <= $distanceUpLeft) {
                        $prediction = $up;
                    } else {
                        $prediction = $upLeft;
                    }

                    $row[$i] = ($row[$i] + $prediction) & 0xFF;
                }
                return $row;

            default:
                throw PdfReadException::streamDecodeFailed('FlateDecode (PNG predictor)');
        }
    }

    /**
     * TIFF predictor 2: every sample is stored as the difference with the
     * same color component of the pixel to its left.
     */
    private function decodeTiff(string $data, int $rowLength, int $colors, int $bitsPerComponent): string
    {
        $output = '';
        $mask = (1 << $bitsPerComponent) - 1;

        for ($offset = 0, $length = strlen($data); $offset < $length; $offset += $rowLength) {
            $row = $this->unpackBytes(substr($data, $offset, $rowLength));
            $count = count($row);

            if ($bitsPerComponent === 8) {
                // Fast path for the most common case: one byte per sample.
                for ($i = $colors; $i < $count; $i++) {
                    $row[$i] = ($row[$i] + $row[$i - $colors]) & 0xFF;
                }
            } else {
                $sampleCount = intdiv($count * 8, $bitsPerComponent);
                for ($sample = $colors; $sample < $sampleCount; $sample++) {
                    $value = $this->readSample($row, $sample, $bitsPerComponent)
                        + $this->readSample($row, $sample - $colors, $bitsPerComponent);
                    $this->writeSample($row, $sample, $bitsPerComponent, $value & $mask);
                }
            }

            $output .= pack('C*', ...$row);
        }

        return $output;
    }

    /** @param array<int, int> $row */
    private function readSample(array $row, int $sample, int $bitsPerComponent): int
    {
        if ($bitsPerComponent === 16) {
            return ($row[$sample * 2] << 8) | $row[$sample * 2 + 1];
        }

        $bit = $sample * $bitsPerComponent;
        $shift = 8 - $bitsPerComponent - $bit % 8;

        return ($row[intdiv($bit, 8)] >> $shift) & ((1 << $bitsPerComponent) - 1);
    }

    /** @param array<int, int> $row */
    private function writeSample(array &$row, int $sample, int $bitsPerComponent, int $value): void
    {
        if ($bitsPerComponent === 16) {
            $row[$sample * 2] = $value >> 8;
            $row[$sample * 2 + 1] = $value & 0xFF;

            return;
        }

        $bit = $sample * $bitsPerComponent;
        $index = intdiv($bit, 8);
        $shift = 8 - $bitsPerComponent - $bit % 8;
        $mask = ((1 << $bitsPerComponent) - 1) << $shift;

        $row[$index] = ($row[$index] & ~$mask & 0xFF) | ($value << $shift);
    }

    /** @return list<int> */
    private function unpackBytes(string $bytes): array
    {
        /** @var list<int> $values */
        $values = array_values(unpack('C*', $bytes) ?: []);

        return $values;
    }

    private function getInteger(PdfDictionary $parms, string $key, int $default): int
    {
        $value = $parms->get($key);

        return $value instanceof PdfInteger ? $value->getValue() : $default;
    }
}
