<?php

declare(strict_types=1);

namespace Worksome\Html2Text;

use Dom\DocumentType;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\ProcessingInstruction;
use Dom\Text;
use ValueError;

final class Html2Text
{
    public static function convert(string $html, Config $config = new Config()): string
    {
        // Strip a UTF-8 byte order mark, so it is not treated as text before the first tag
        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            $html = substr($html, 3);
        }

        $isOfficeDocument = self::isOfficeDocument($html);

        if ($isOfficeDocument) {
            // remove office namespace paragraphs, including any with attributes
            $html = (string) preg_replace('#</?o:p\b[^>]*>#i', '', $html);
        }

        $html = self::fixNewlines($html);

        $doc = self::getDocument($html, $config);

        $output = self::iterateOverNode($doc, null, false, $isOfficeDocument, $config);

        // process output for whitespace/newlines
        return self::processWhitespaceNewlines($output);
    }

    /**
     * Unify newlines; in particular, \r\n becomes \n, and
     * then \r becomes \n. This means that all newlines (Unix, Windows, Mac)
     * all become \ns.
     */
    private static function fixNewlines(string $text): string
    {
        // Replace \r\n to \n
        $text = str_replace("\r\n", "\n", $text);

        // Remove \rs
        return str_replace("\r", "\n", $text);
    }

    /** @return array<string> */
    private static function nbspCodes(): array
    {
        return [
            "\u{00A0}", // no-break space
        ];
    }

    /** @return array<string> */
    private static function zwnjCodes(): array
    {
        return [
            "\u{200C}", // zero-width non-joiner
        ];
    }

    /**
     * Characters that browsers do not render, and which are commonly used to pad email preheaders.
     *
     * The zero-width joiner (U+200D) is deliberately not included, as it is part of emoji sequences.
     *
     * @return array<string>
     */
    private static function invisibleCodes(): array
    {
        return [
            "\u{00AD}", // soft hyphen
            "\u{034F}", // combining grapheme joiner
            "\u{200B}", // zero-width space
            "\u{2060}", // word joiner
            "\u{FEFF}", // zero-width no-break space (byte order mark)
        ];
    }

    private static function processWhitespaceNewlines(string $text): string
    {
        // remove excess spaces around tabs
        $text = (string) preg_replace("/ *\t */im", "\t", $text);

        // remove leading whitespace
        $text = ltrim($text);

        // remove leading spaces on each line
        $text = (string) preg_replace("/\n[ \t]*/im", "\n", $text);

        // Convert non-breaking spaces to regular spaces to prevent output issues,
        // do it here, so they do NOT get removed with other leading spaces, as they
        // are sometimes used for indentation
        $text = self::renderText($text);

        // Remove trailing whitespace
        $text = rtrim($text);

        // Remove trailing spaces on each line
        $text = (string) preg_replace("/[ \t]*\n/im", "\n", $text);

        // Unarmor pre blocks
        $text = self::fixNewLines($text);

        // Remove unnecessary empty lines
        return (string) preg_replace("/\n\n\n*/im", "\n\n", $text);
    }

    private static function isOfficeDocument(string $html): bool
    {
        return str_contains($html, 'urn:schemas-microsoft-com:office');
    }

    private static function hasClass(Node $node, string $class): bool
    {
        $classes = preg_split('/\s+/', trim(self::attribute($node, 'class')), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return in_array($class, $classes, true);
    }

    /** Get an attribute's value, or an empty string if the node is not an element or does not have the attribute. */
    private static function attribute(Node $node, string $name): string
    {
        return $node instanceof Element ? ($node->getAttribute($name) ?? '') : '';
    }

    /** Get a node's lowercase name, e.g. `div` for elements (whose `nodeName` is uppercase) or `#text`. */
    private static function nodeName(Node $node): string
    {
        return strtolower($node instanceof Element ? $node->localName : $node->nodeName);
    }

    private static function isWhitespace(string $text): bool
    {
        return strlen(trim(self::renderText($text), "\n\r\t ")) === 0;
    }

    /** @throws Html2TextException */
    private static function getDocument(string $html, Config $config): HTMLDocument
    {
        if (trim($html) === '') {
            return HTMLDocument::createEmpty();
        }

        $characterSet = match ($config->characterSet) {
            'auto' => self::detectCharacterSet($html),
            default => $config->characterSet,
        };

        // The HTML5 parser reports parse errors as warnings, which frameworks such as Laravel convert into
        // exceptions, so they are suppressed with `LIBXML_NOERROR`.
        try {
            return HTMLDocument::createFromString($html, LIBXML_NOERROR, $characterSet);
        } catch (ValueError $exception) {
            if ($characterSet === null) {
                throw $exception;
            }

            // The parser only supports the character sets in the WHATWG Encoding Standard, so any other
            // character set is converted to UTF-8 with mbstring or iconv first.
        }

        return HTMLDocument::createFromString(self::convertToUtf8($html, $characterSet), LIBXML_NOERROR, 'UTF-8');
    }

    /**
     * Choose the character set to parse the HTML with, or `null` to let the parser use a byte order mark or a
     * character set declared in a `<meta>` tag (falling back to UTF-8).
     *
     * Valid UTF-8 is always parsed as UTF-8, even if a `<meta>` tag declares another character set, as emails are
     * often re-encoded without their declarations being updated. Invalid UTF-8 with no byte order mark or
     * declaration falls back to windows-1252, which browsers use for Latin-1 content.
     */
    private static function detectCharacterSet(string $html): string|null
    {
        if (mb_check_encoding($html, 'UTF-8')) {
            return 'UTF-8';
        }

        $hasUtf16ByteOrderMark = str_starts_with($html, "\xFE\xFF") || str_starts_with($html, "\xFF\xFE");

        if ($hasUtf16ByteOrderMark || self::hasDeclaredCharacterSet($html)) {
            return null;
        }

        return 'windows-1252';
    }

    /**
     * Whether a `<meta>` tag in the first 1024 bytes (outside comments) declares a character set, with either a
     * `charset` attribute or an `http-equiv` attribute and a `content` attribute that contains `charset=`.
     */
    private static function hasDeclaredCharacterSet(string $html): bool
    {
        $html = (string) preg_replace('/<!--.*?(?:-->|$)/s', '', substr($html, 0, 1024));

        preg_match_all('/<meta\b([^>]*)>?/i', $html, $tags);

        foreach ($tags[1] as $tag) {
            preg_match_all(
                '/([^\s"\'=\/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]*)))?/',
                $tag,
                $matches,
                PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL,
            );

            $attributes = [];
            foreach ($matches as $match) {
                $attributes[strtolower($match[1])] ??= $match[2] ?? $match[3] ?? $match[4] ?? '';
            }

            if (isset($attributes['charset'])) {
                return true;
            }

            if (isset($attributes['http-equiv'], $attributes['content'])
                && preg_match('/charset\s*=/i', $attributes['content']) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @throws Html2TextException */
    private static function convertToUtf8(string $html, string $characterSet): string
    {
        try {
            $converted = mb_convert_encoding($html, 'UTF-8', $characterSet);
        } catch (ValueError) {
            // mbstring does not support every character set, so iconv is used as a fallback.
            $converted = function_exists('iconv') ? @iconv($characterSet, 'UTF-8', $html) : false;
        }

        if ($converted === false) {
            throw new Html2TextException("Could not convert HTML from the [{$characterSet}] character set.", $html);
        }

        return $converted;
    }

    /**
     * Replace any special characters with simple text versions, to prevent output issues:
     * - Convert non-breaking spaces to regular spaces; and
     * - Convert zero-width non-joiners to '' (nothing).
     *
     * This is to match our goal of rendering documents as they would be rendered
     * by a browser.
     */
    private static function renderText(string $text): string
    {
        $text = str_replace(self::nbspCodes(), ' ', $text);

        return str_replace([...self::zwnjCodes(), ...self::invisibleCodes()], '', $text);
    }

    private static function nextChildName(Node $node): string|null
    {
        // get the next child
        $nextNode = $node->nextSibling;
        while ($nextNode != null) {
            if ($nextNode instanceof Text) {
                if (! self::isWhitespace($nextNode->wholeText)) {
                    break;
                }
            }

            if ($nextNode instanceof Element) {
                break;
            }

            $nextNode = $nextNode->nextSibling;
        }

        $nextName = null;
        if ($nextNode instanceof Element || $nextNode instanceof Text) {
            $nextName = self::nodeName($nextNode);
        }

        return $nextName;
    }

    private static function iterateOverNode(
        Node $node,
        string|null $prevName,
        bool $inPre,
        bool $isOfficeDocument,
        Config $config,
    ): string {
        if ($node instanceof Text) {
            // Replace whitespace characters with a space (equivalent to \s)
            if ($inPre) {
                $text = "\n" . trim(self::renderText($node->wholeText), "\n\r\t ") . "\n";

                // Remove trailing whitespace only
                $text = (string) preg_replace("/[ \t]*\n/im", "\n", $text);

                // armor newlines with \r.
                return str_replace("\n", "\r", $text);
            } else {
                $text = self::renderText($node->wholeText);
                $text = (string) preg_replace('/[\\t\\n\\f\\r ]+/im', ' ', $text);

                if (! self::isWhitespace($text) && ($prevName == 'p' || $prevName == 'div')) {
                    return "\n" . $text;
                }

                return $text;
            }
        }

        if ($node instanceof DocumentType || $node instanceof ProcessingInstruction) {
            return '';
        }

        if ($node instanceof Element && $node->hasAttribute('data-hidden-plaintext')) {
            return '';
        }

        $name = self::nodeName($node);
        $nextName = self::nextChildName($node);

        // start whitespace
        switch ($name) {
            case 'hr':
                $prefix = '';
                if ($prevName != null) {
                    $prefix = "\n";
                }

                return $prefix . "---------------------------------------------------------------\n";

            case 'style':
            case 'head':
            case 'title':
            case 'meta':
            case 'script':
                // ignore these tags
                return '';

            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
            case 'ol':
            case 'ul':
            case 'pre':
                // add two newlines
                $output = "\n\n";

                break;

            case 'td':
            case 'th':
                // add tab char to separate table fields
                $output = "\t";

                break;

            case 'p':
                // Microsoft exchange emails often include HTML which, when passed through
                // html2text, results in lots of double line returns everywhere.
                //
                // To fix this, for any p element with a className of `MsoNormal` (the standard
                // classname in any Microsoft export or outlook for a paragraph that behaves
                // like a line return) we skip the first line returns and set the name to br.
                if ($isOfficeDocument && self::hasClass($node, 'MsoNormal')) {
                    $output = '';
                    $name = 'br';

                    break;
                }

                // add two lines
                $output = "\n\n";

                break;

            case 'tr':
                // add one line
                $output = "\n";

                break;

            case 'div':
                $output = '';
                if ($prevName !== null) {
                    // add one line
                    $output .= "\n";
                }

                break;

            case 'li':
                $output = '- ';

                break;

            default:
                // print out contents of unknown tags
                $output = '';

                break;
        }

        if ($node->hasChildNodes()) {
            $n = $node->firstChild;
            $previousSiblingNames = [];
            $previousSiblingName = null;

            $parts = [];
            $trailing_whitespace = 0;

            while ($n != null) {
                $text = self::iterateOverNode(
                    $n,
                    $previousSiblingName,
                    $inPre || $name == 'pre',
                    $isOfficeDocument,
                    $config
                );

                // Pass current node name to next child, as previousSibling does not appear to get populated
                if ($n instanceof DocumentType
                    || $n instanceof ProcessingInstruction
                    || ($n instanceof Element && self::nodeName($n) === 'template')
                    || ($n instanceof Text && self::isWhitespace($text))) {
                    // Keep current previousSiblingName, these are invisible (`template` contents are not rendered)
                    $trailing_whitespace++;
                } else {
                    $previousSiblingName = self::nodeName($n);
                    $previousSiblingNames[] = $previousSiblingName;
                    $trailing_whitespace = 0;
                }

                $node->removeChild($n);
                $n = $node->firstChild;

                $parts[] = $text;
            }

            // Remove trailing whitespace, important for the br check below
            while ($trailing_whitespace-- > 0) {
                array_pop($parts);
            }

            // suppress last br tag inside a node list if follows text
            $last_name = array_pop($previousSiblingNames);
            if ($last_name === 'br') {
                $last_name = array_pop($previousSiblingNames);
                if ($last_name === '#text') {
                    array_pop($parts);
                }
            }

            $output .= implode('', $parts);
        }

        // end whitespace
        switch ($name) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
            case 'pre':
            case 'p':
                // add two lines
                $output .= "\n\n";

                break;

            case 'br':
                // add one line
                $output .= "\n";

                break;

            case 'div':
                break;

            case 'a':
                // links are returned in [text](link) format
                $href = self::attribute($node, 'href');

                $output = trim($output);

                // remove double [[ ]] s from linking images
                if (str_starts_with($output, '[') && str_ends_with($output, ']')) {
                    $output = substr($output, 1, strlen($output) - 2);

                    // for linking images, the title of the <a> overrides the title of the <img>
                    if (self::attribute($node, 'title') !== '') {
                        $output = self::attribute($node, 'title');
                    }
                }

                // if there is no link text, but a title attr
                if ($output === '' && self::attribute($node, 'title') !== '') {
                    $output = self::attribute($node, 'title');
                }

                if ($href === '') {
                    // it doesn't link anywhere
                    if (self::attribute($node, 'name') !== '') {
                        $output = $config->dropLinks ? "$output" : "[$output]";
                    }
                } else {
                    if (
                        $href === $output
                        || $href === "mailto:{$output}"
                        || $href === "http://{$output}"
                        || $href === "https://{$output}"
                    ) {
                        // link to the same address: just use link
                        $output = "$output";
                    } else {
                        // replace it
                        if ($output) {
                            $output = $config->dropLinks ? "{$output}" : "[$output]($href)";
                        } else {
                            // empty string
                            $output = "$href";
                        }
                    }
                }

                // does the next node require additional whitespace?
                switch ($nextName) {
                    case 'h1':
                    case 'h2':
                    case 'h3':
                    case 'h4':
                    case 'h5':
                    case 'h6':
                        $output .= "\n";

                        break;
                }

                break;

            case 'img':
                if (self::attribute($node, 'title') !== '') {
                    $output = '[' . self::attribute($node, 'title') . ']';
                } elseif (self::attribute($node, 'alt') !== '') {
                    $output = '[' . self::attribute($node, 'alt') . ']';
                } else {
                    $output = '';
                }

                break;

            case 'li':
                $output .= "\n";

                break;

            case 'blockquote':
                // process quoted text for whitespace/newlines
                $output = self::processWhitespaceNewlines($output);

                // add leading newline
                $output = "\n" . $output;

                // prepend '> ' at the beginning of all lines
                $output = (string) preg_replace("/\n/im", "\n> ", $output);

                // replace leading '> >' with '>>'
                $output = (string) preg_replace("/\n> >/im", "\n>>", $output);

                // add another leading newline and trailing newlines
                $output = "\n" . $output . "\n\n";

                break;
            default:
                // do nothing
        }

        return $output;
    }
}
