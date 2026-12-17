<?php

declare(strict_types=1);

namespace PhpPdf\Reader;

use PhpPdf\Encryption\PdfEncryptionContext;
use PhpPdf\Object\PdfArray;
use PhpPdf\Object\PdfBoolean;
use PhpPdf\Object\PdfDictionary;
use PhpPdf\Object\PdfIndirectReference;
use PhpPdf\Object\PdfInteger;
use PhpPdf\Object\PdfName;
use PhpPdf\Object\PdfNull;
use PhpPdf\Object\PdfObject;
use PhpPdf\Object\PdfObjectSource;
use PhpPdf\Object\PdfRawStreamData;
use PhpPdf\Object\PdfReal;
use PhpPdf\Object\PdfStream;
use PhpPdf\Object\PdfString;
use PhpPdf\Reader\Exception\PdfReadException;

/**
 * Parses PDF objects from a PdfLexer token stream.
 *
 * Produces standard PdfObject instances (the same types used during writing),
 * so parsed documents can be re-serialized or merged with new content.
 * Stream data is decoded eagerly using the /Filter chain so the serializer
 * can re-apply compression. Decoding stops at the first filter the parser
 * cannot decode (such as DCTDecode): that filter and the ones after it stay
 * in the dictionary, with their /DecodeParms, and the bytes stay encoded.
 */
final class PdfObjectParser
{
    private const int INFLATE_CHUNK_SIZE = 8192;

    public function __construct(
        private readonly PdfLexer $lexer,
        private readonly ?PdfEncryptionContext $decryptionContext = null,
        private readonly int $objectNumber = 0,
        private readonly int $generationNumber = 0,
        private readonly ?PdfObjectSource $objectSource = null,
    ) {
    }

    public function parseObject(): PdfObject
    {
        $token = $this->lexer->readToken();

        switch ($token->type) {
            case PdfTokenType::Integer:
                return $this->maybeIndirectReference($token);
            case PdfTokenType::Real:
                return new PdfReal((float) $token->value);
            case PdfTokenType::String:
                $value = $token->value;
                if ($this->decryptionContext !== null && $this->shouldDecrypt()) {
                    $value = $this->decryptionContext->decrypt(
                        $value,
                        $this->objectNumber,
                        $this->generationNumber,
                    );
                }
                return new PdfString($value);
            case PdfTokenType::Name:
                return new PdfName($token->value);
            case PdfTokenType::ArrayStart:
                return $this->parseArray();
            case PdfTokenType::DictStart:
                return $this->parseDictionaryOrStream();
            case PdfTokenType::Keyword:
                return $this->parseKeyword($token->value);
            default:
                throw PdfReadException::unexpectedToken('object', $token->value ?: 'EOF');
        }
    }

    /**
     * Parses an indirect object wrapper: `n g obj <value> endobj`.
     *
     * @return array{int, int, PdfObject}|null null at EOF
     */
    public function parseIndirectObject(): ?array
    {
        $t1 = $this->lexer->readToken();
        if ($t1->type === PdfTokenType::Eof) {
            return null;
        }
        if ($t1->type !== PdfTokenType::Integer) {
            throw PdfReadException::unexpectedToken('object number', $t1->value);
        }

        $t2 = $this->lexer->readToken();
        if ($t2->type !== PdfTokenType::Integer) {
            throw PdfReadException::unexpectedToken('generation number', $t2->value);
        }

        $tObj = $this->lexer->readToken();
        if ($tObj->type !== PdfTokenType::Keyword || $tObj->value !== 'obj') {
            throw PdfReadException::unexpectedToken('obj', $tObj->value);
        }

        $object = $this->parseObject();

        // Consume 'endobj'. For streams 'endstream' was consumed during parseStream()
        // so 'endobj' is the very next token. Be lenient about malformed files.
        $end = $this->lexer->readToken();
        if ($end->type !== PdfTokenType::Keyword || $end->value !== 'endobj') {
            // Not a fatal error — some PDF generators omit endobj.
        }

        return [(int) $t1->value, (int) $t2->value, $object];
    }

    // -------------------------------------------------------------------------
    // Private parsing helpers
    // -------------------------------------------------------------------------

    private function maybeIndirectReference(PdfToken $intToken): PdfObject
    {
        // Lookahead 2 tokens: if they are <integer> R then it's an indirect ref.
        $t2 = $this->lexer->peekToken(1);
        if ($t2->type !== PdfTokenType::Integer) {
            return new PdfInteger((int) $intToken->value);
        }

        $t3 = $this->lexer->peekToken(2);
        if ($t3->type !== PdfTokenType::Keyword || $t3->value !== 'R') {
            return new PdfInteger((int) $intToken->value);
        }

        $this->lexer->readToken(); // consume generation number
        $this->lexer->readToken(); // consume R

        return new PdfIndirectReference((int) $intToken->value, (int) $t2->value);
    }

    private function parseArray(): PdfArray
    {
        $items = [];
        while (true) {
            $peek = $this->lexer->peekToken(1);
            if ($peek->type === PdfTokenType::ArrayEnd) {
                $this->lexer->readToken();
                break;
            }
            if ($peek->type === PdfTokenType::Eof) {
                throw PdfReadException::unexpectedEndOfFile();
            }
            $items[] = $this->parseObject();
        }
        return new PdfArray($items);
    }

    private function parseDictionaryOrStream(): PdfDictionary|PdfStream
    {
        $dict = $this->parseDictionaryEntries();

        $peek = $this->lexer->peekToken(1);
        if ($peek->type === PdfTokenType::Keyword && $peek->value === 'stream') {
            $this->lexer->readToken(); // consume 'stream'
            return $this->parseStream($dict);
        }

        return $dict;
    }

    private function parseDictionaryEntries(): PdfDictionary
    {
        $entries = [];
        while (true) {
            $peek = $this->lexer->peekToken(1);
            if ($peek->type === PdfTokenType::DictEnd) {
                $this->lexer->readToken();
                break;
            }
            if ($peek->type === PdfTokenType::Eof) {
                throw PdfReadException::unexpectedEndOfFile();
            }

            $keyToken = $this->lexer->readToken();
            if ($keyToken->type !== PdfTokenType::Name) {
                throw PdfReadException::unexpectedToken('name key', $keyToken->value);
            }

            $value = $this->parseObject();
            $entries[$keyToken->value] = $value;
        }
        return new PdfDictionary($entries);
    }

    private function parseStream(PdfDictionary $dict): PdfStream
    {
        // The PDF spec mandates either \r\n or \n immediately after 'stream'.
        $this->lexer->consumeStreamNewline();

        $length = $this->getStreamLength($dict);
        $rawData = $this->readStreamContent($length);

        // Consume 'endstream' (skipWhitespace handles any \r\n before it).
        $endToken = $this->lexer->readToken();
        if ($endToken->type !== PdfTokenType::Keyword || $endToken->value !== 'endstream') {
            // Lenient: some generators have quirks around endstream placement.
        }

        // Per spec §7.6.5: decrypt BEFORE decompressing (writer compresses then encrypts).
        if ($this->decryptionContext !== null && $this->shouldDecrypt()) {
            $rawData = $this->decryptionContext->decrypt(
                $rawData,
                $this->objectNumber,
                $this->generationNumber,
            );
        }

        $chain = $this->getFilterChain($dict);
        [$decoded, $decodedCount] = $this->decodeStreamData($rawData, $chain);
        $cleanDict = $this->stripStreamFilters($dict, array_slice($chain, $decodedCount));

        return new PdfStream($cleanDict, new PdfRawStreamData($decoded));
    }

    private function getStreamLength(PdfDictionary $dict): int
    {
        $val = $dict->get('Length');
        if ($val === null) {
            return 0;
        }
        if ($val instanceof PdfInteger) {
            return $val->getValue();
        }
        if ($val instanceof PdfIndirectReference) {
            return $this->resolveStreamLength($val);
        }
        return 0;
    }

    /**
     * Resolves an indirect /Length (common in incrementally written PDFs)
     * through the object source. Returns 0, so the caller falls back to
     * scanning for 'endstream', when the length cannot be resolved.
     */
    private function resolveStreamLength(PdfIndirectReference $reference): int
    {
        if ($this->objectSource === null) {
            return 0;
        }

        // Loading the length object may move the shared lexer: restore it.
        $position = $this->lexer->position();
        try {
            $length = $this->objectSource->getObject($reference);
        } catch (PdfReadException) {
            return 0;
        } finally {
            $this->lexer->seekTo($position);
        }

        return $length instanceof PdfInteger && $length->getValue() > 0 ? $length->getValue() : 0;
    }

    /**
     * Strips the single end-of-line marker that precedes 'endstream'. Only one
     * is removed: binary stream data may itself end in CR or LF bytes.
     */
    private function stripEndOfLine(string $data): string
    {
        if (str_ends_with($data, "\r\n")) {
            return substr($data, 0, -2);
        }
        if (str_ends_with($data, "\n") || str_ends_with($data, "\r")) {
            return substr($data, 0, -1);
        }
        return $data;
    }

    private function readStreamContent(int $length): string
    {
        if ($length > 0) {
            return $this->lexer->readRawBytes($length);
        }

        // Fallback: scan byte-by-byte until 'endstream'.
        // This is slow but handles a missing or unresolvable /Length.
        $data = '';
        $marker = 'endstream';
        $markerLen = strlen($marker);

        while (true) {
            $byte = $this->lexer->readRawBytes(1);
            if ($byte === '') {
                break;
            }
            $data .= $byte;
            if (str_ends_with($data, $marker)) {
                $data = $this->stripEndOfLine(substr($data, 0, -$markerLen));
                // Push a synthetic token so the caller's readToken() still sees 'endstream'.
                $this->lexer->pushToken(new PdfToken(PdfTokenType::Keyword, 'endstream'));
                break;
            }
        }

        return $data;
    }

    /**
     * Pairs every filter of the stream with its decode parameters. /DecodeParms
     * is a dictionary for a single filter, or an array that runs parallel to
     * the filter array.
     *
     * @return list<array{PdfObject, ?PdfObject}>
     */
    private function getFilterChain(PdfDictionary $dict): array
    {
        $filter = $this->getDictEntry($dict, 'Filter');
        if ($filter === null) {
            return [];
        }

        $filters = $filter instanceof PdfArray ? $filter->getItems() : [$filter];
        $parms = $this->getDictEntry($dict, 'DecodeParms');
        $parmsPerFilter = $parms instanceof PdfArray ? $parms->getItems() : [$parms];

        $chain = [];
        foreach (array_values($filters) as $index => $f) {
            $chain[] = [$f, $parmsPerFilter[$index] ?? null];
        }

        return $chain;
    }

    /**
     * Decodes the filters of the chain in order, up to the first one the
     * parser does not support.
     *
     * @param list<array{PdfObject, ?PdfObject}> $chain
     * @return array{string, int} the data and the number of filters decoded
     */
    private function decodeStreamData(string $data, array $chain): array
    {
        foreach ($chain as $index => [$f, $filterParms]) {
            if (!$f instanceof PdfName) {
                return [$data, $index];
            }

            $decoded = $this->applyFilter($data, $f->getValue());
            if ($decoded === null) {
                return [$data, $index];
            }

            $data = $decoded;
            if ($f->getValue() === 'FlateDecode' && $filterParms instanceof PdfDictionary) {
                $data = (new PdfPredictorDecoder())->decode($data, $filterParms);
            }
        }

        return [$data, count($chain)];
    }

    /** Returns null when the parser does not support the filter. */
    private function applyFilter(string $data, string $filterName): ?string
    {
        switch ($filterName) {
            case 'FlateDecode':
                return $this->inflate($data);

            case 'ASCIIHexDecode':
                $hex = preg_replace('/\s+/', '', $data);
                $hex = rtrim($hex ?? '', '>');
                if (strlen($hex) % 2 !== 0) {
                    $hex .= '0';
                }
                return hex2bin($hex) ?: '';

            case 'ASCII85Decode':
                return $this->decodeAscii85($data);

            default:
                return null;
        }
    }

    /**
     * Inflates FlateDecode data, tolerating the damage that real-world producers
     * commonly leave behind: a wrong or missing Adler-32 checksum, a truncated
     * end, or a missing zlib header. Like pdf.js, qpdf and poppler, it keeps
     * whatever output was produced before the data became unreadable.
     */
    private function inflate(string $data): string
    {
        // Some PDF producers omit the empty deflate block and write only the
        // zlib header and the Adler-32 checksum of an empty string.
        if (strlen($data) === 6 && $this->hasZlibHeader($data) && substr($data, 2) === "\x00\x00\x00\x01") {
            return '';
        }

        $decoded = @gzuncompress($data);
        if ($decoded !== false) {
            return $decoded;
        }

        // Inflate the raw deflate data, so the zlib checksum is never verified.
        $raw = $this->hasZlibHeader($data) ? substr($data, 2) : $data;
        $context = inflate_init(ZLIB_ENCODING_RAW) ?: throw PdfReadException::streamDecodeFailed('FlateDecode');
        $decoded = '';

        // Feed the data in chunks so the output of the chunks before a
        // corrupt one is kept.
        foreach (str_split($raw, self::INFLATE_CHUNK_SIZE) as $chunk) {
            $output = @inflate_add($context, $chunk, ZLIB_SYNC_FLUSH);
            if ($output === false) {
                break;
            }
            $decoded .= $output;
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }

        // A stream that reached its end without output is empty, not damaged.
        if ($decoded === '' && inflate_get_status($context) !== ZLIB_STREAM_END) {
            throw PdfReadException::streamDecodeFailed('FlateDecode');
        }

        return $decoded;
    }

    /**
     * Checks the two-byte zlib header (RFC 1950): deflate compression method
     * and a header checksum that is a multiple of 31.
     */
    private function hasZlibHeader(string $data): bool
    {
        if (strlen($data) < 2) {
            return false;
        }

        $cmf = ord($data[0]);
        $flg = ord($data[1]);

        return ($cmf & 0x0F) === 8 && (($cmf << 8) | $flg) % 31 === 0;
    }

    private function decodeAscii85(string $data): string
    {
        $data = rtrim($data, "~> \r\n");
        $result = '';
        $group = '';

        for ($i = 0, $len = strlen($data); $i < $len; $i++) {
            $c = $data[$i];
            if ($c === 'z') {
                $result .= "\x00\x00\x00\x00";
                continue;
            }
            $ord = ord($c);
            if ($ord < 33 || $ord > 117) {
                continue; // whitespace or out-of-range: skip
            }
            $group .= $c;
            if (strlen($group) === 5) {
                $value = 0;
                for ($j = 0; $j < 5; $j++) {
                    $value = $value * 85 + (ord($group[$j]) - 33);
                }
                $result .= pack('N', $value);
                $group = '';
            }
        }

        if ($group !== '') {
            $padded = str_pad($group, 5, 'u');
            $value = 0;
            for ($j = 0; $j < 5; $j++) {
                $value = $value * 85 + (ord($padded[$j]) - 33);
            }
            $result .= substr(pack('N', $value), 0, strlen($group) - 1);
        }

        return $result;
    }

    /**
     * Removes /Length and the filters that were decoded. The filters that were
     * not decoded stay, with their decode parameters, since the bytes are still
     * encoded with them.
     *
     * @param list<array{PdfObject, ?PdfObject}> $remaining
     */
    private function stripStreamFilters(PdfDictionary $dict, array $remaining): PdfDictionary
    {
        $entries = $dict->getEntries();
        unset($entries['Filter'], $entries['DecodeParms'], $entries['Length']);

        if ($remaining === []) {
            return new PdfDictionary($entries);
        }

        $filters = array_column($remaining, 0);
        $parms = array_map(static fn (?PdfObject $p) => $p ?? new PdfNull(), array_column($remaining, 1));
        $hasParms = array_filter($parms, static fn (PdfObject $p) => !$p instanceof PdfNull) !== [];

        if (count($remaining) === 1) {
            $entries['Filter'] = $filters[0];
            if ($hasParms) {
                $entries['DecodeParms'] = $parms[0];
            }
        } else {
            $entries['Filter'] = new PdfArray($filters);
            if ($hasParms) {
                $entries['DecodeParms'] = new PdfArray($parms);
            }
        }

        return new PdfDictionary($entries);
    }

    private function getDictEntry(PdfDictionary $dict, string $key): ?PdfObject
    {
        return $dict->get($key);
    }

    private function shouldDecrypt(): bool
    {
        return $this->decryptionContext !== null
            && $this->decryptionContext->shouldEncryptObject($this->objectNumber);
    }

    private function parseKeyword(string $keyword): PdfObject
    {
        return match ($keyword) {
            'true' => new PdfBoolean(true),
            'false' => new PdfBoolean(false),
            'null' => new PdfNull(),
            default => throw PdfReadException::unexpectedToken('object value', $keyword),
        };
    }
}
