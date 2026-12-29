<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\{InlineParserInterface, InlineParserMatch};
use League\CommonMark\Parser\InlineParserContext;

/**
 * Makes a link of a bare address, as the library does. The library takes the closing brackets that
 * belong to the sentence off the end byte by byte, which can leave half a letter in the link: text
 * that no JSON can hold. Such a link ends before that letter here.
 */
final class Autolinks implements InlineParserInterface
{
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

        if (! $this->parser->parse($inlineContext)) {
            return false;
        }

        $link = $inlineContext->getContainer()->lastChild();
        $label = $link?->firstChild();

        if ($link instanceof Link && $label instanceof Text && ! mb_check_encoding($link->getUrl(), 'UTF-8')) {
            $link->setUrl(self::whole($link->getUrl()));
            $label->setLiteral(self::whole($label->getLiteral()));

            // The library's own position is after the letter it cut.
            $cursor->restoreState($start);
            $cursor->advanceBy(mb_strlen($label->getLiteral(), 'UTF-8'));
        }

        return true;
    }

    private static function whole(string $text): string
    {
        return (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/D', '', $text);
    }
}
