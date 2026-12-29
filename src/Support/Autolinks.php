<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\{InlineParserInterface, InlineParserMatch};
use League\CommonMark\Parser\InlineParserContext;

/**
 * Makes a link of a bare address, as the library does, and decides here which signs at its end belong
 * to the sentence: as GitHub does, and the library since 2.12. An earlier one takes as many bytes off
 * the end as there are closing brackets too many, which can leave half a letter: text that no JSON can hold.
 */
final class Autolinks implements InlineParserInterface
{
    /** An address as the library reads it before it takes anything off the end. */
    private const WHOLE = '~^(?:[a-z]+://)?[^/?#]++(?:[\pL\pN._\~!$&\'()*+,;=:@/-]|%[0-9a-f]{2})*+'
        .'(?:\?(?:[\pL\pN._\~!$&\'()*+,;=:@/?[\]-]|%[0-9a-f]{2})*+)?+(?:\#(?:[\pL\pN._\~!$&\'()*+,;=:@/?-]|%[0-9a-f]{2})*+)?+$~Diu';

    private readonly UrlAutolinkParser $parser;

    public function __construct()
    {
        $this->parser = new UrlAutolinkParser();
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return $this->parser->getMatchDefinition();
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $start = $cursor->saveState();
        $from = $cursor->getBytePosition();

        if (! $this->parser->parse($inlineContext)) {
            return false;
        }

        $link = $inlineContext->getContainer()->lastChild();
        $label = $link?->firstChild();

        if (! $link instanceof Link || ! $label instanceof Text) {
            return true;
        }

        $found = $label->getLiteral();
        $address = self::trimmed(self::withWhatWasCut($found, substr($cursor->getLine(), $from + strlen($found))));

        if ($address !== $found) {
            $link->setUrl(substr($link->getUrl(), 0, -strlen($found)).$address);
            $label->setLiteral($address);
            $cursor->restoreState($start);
            $cursor->advanceBy(mb_strlen($address, 'UTF-8'));
        }

        return true;
    }

    /** What was cut ends with a closing bracket and has as many bytes as the whole has closing brackets too many. */
    private static function withWhatWasCut(string $address, string $rest): string
    {
        $missing = substr_count($address, ')') - substr_count($address, '(');

        for ($length = 1; $missing >= 0 && $length <= strlen($rest); $length++) {
            $sign = $rest[$length - 1];
            $missing -= match ($sign) {
                ')' => 0,
                '(' => 2,
                default => 1,
            };

            if ($sign === ')' && $missing === 0) {
                $whole = $address.substr($rest, 0, $length);

                return preg_match(self::WHOLE, $whole) === 1 ? $whole : $address;
            }
        }

        return $address;
    }

    /** Without the marks, the entities and the closing brackets of the sentence, taken off the end one by one. */
    private static function trimmed(string $address): string
    {
        $extra = substr_count($address, ')') - substr_count($address, '(');

        for ($end = strlen($address); $end > 0;) {
            $sign = $address[$end - 1];

            if ($sign === ')' && $extra > 0) {
                $extra--;
                $end--;
            } elseif ($sign === ';') {
                $name = $end - 1;
                while ($name > 0 && ctype_alnum($address[$name - 1])) {
                    $name--;
                }
                $end = $name > 0 && $name < $end - 1 && $address[$name - 1] === '&' ? $name - 1 : $end - 1;
            } elseif (str_contains('?!.,:*_~\'"', $sign)) {
                $end--;
            } else {
                break;
            }
        }

        return substr($address, 0, $end);
    }
}
