<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\{BlockQuote, ListBlock, ListItem, ThematicBreak};
use League\CommonMark\Extension\CommonMark\Node\Inline\{Image, Link};
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\Table\{Table, TableRow, TableSection};
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\{Node, StringContainerInterface};
use League\CommonMark\Parser\MarkdownParser;

/**
 * Markdown as people read it where nothing draws it: an e-mail, Slack, a notification. Steps keep their
 * numbers, a link is followed by its address, and an image is its name.
 */
final class PlainText
{
    private static ?MarkdownParser $parser = null;

    public static function of(string $markdown): string
    {
        return trim(self::block(self::parser()->parse($markdown)));
    }

    /** The other way: Markdown that reads as this plain text, for one that goes below a formatted one. */
    public static function toMarkdown(string $text): string
    {
        return implode("\n", array_map(function (string $line): string {
            // Every second part is an address, which readers make a link of.
            $parts = (array) preg_split('~((?:https?://|www\.)\S+)~i', trim($line), -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $index => $part) {
                $parts[$index] = $index % 2 === 1 ? $part : preg_replace('/[\\\\`*_~\[\]<>&!|]/', '\\\\$0', (string) $part);
            }

            // What would make the line a heading, a list, a rule or the edge of a table.
            return (string) preg_replace(['/^(?=[#+=:-])/', '/^(\d{1,9})(?=[.)])/'], ['\\\\', '$1\\\\'], implode('', $parts));
        }, (array) preg_split('/\R/u', $text)));
    }

    private static function parser(): MarkdownParser
    {
        if (self::$parser === null) {
            $environment = new Environment(['max_nesting_level' => 20]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new GithubFlavoredMarkdownExtension());
            $environment->addInlineParser(new Autolinks(), 10); // before the library's own
            self::$parser = new MarkdownParser($environment);
        }

        return self::$parser;
    }

    private static function block(Node $node): string
    {
        return match (true) {
            $node instanceof ThematicBreak => '',
            $node instanceof ListBlock => self::items($node),
            $node instanceof Document, $node instanceof BlockQuote => self::join($node, "\n\n"),
            $node instanceof ListItem, $node instanceof Table, $node instanceof TableSection => self::join($node, "\n"),
            $node instanceof TableRow => self::join($node, ' | '),
            $node instanceof StringContainerInterface => rtrim($node->getLiteral()),
            default => self::inline($node),
        };
    }

    private static function join(Node $node, string $between): string
    {
        $parts = [];
        foreach ($node->children() as $child) {
            $parts[] = self::block($child);
        }

        return implode($between, array_filter($parts, fn (string $part) => $part !== ''));
    }

    private static function items(ListBlock $list): string
    {
        $data = $list->getListData();
        $number = $data->type === ListBlock::TYPE_ORDERED ? ($data->start ?? 1) : null;
        $lines = [];

        foreach ($list->children() as $item) {
            $mark = $number === null ? '- ' : $number++.'. ';
            $text = self::join($item, "\n");
            $lines[] = rtrim($mark.preg_replace('/\n(?!\n|$)/', "\n".str_repeat(' ', strlen($mark)), $text));
        }

        return implode("\n", $lines);
    }

    private static function inline(Node $node): string
    {
        $text = '';
        foreach ($node->children() as $child) {
            $text .= match (true) {
                $child instanceof Newline => "\n",
                $child instanceof TaskListItemMarker => $child->isChecked() ? '[x]' : '[ ]',
                $child instanceof Image => self::inline($child),
                $child instanceof Link => self::link($child),
                $child instanceof StringContainerInterface => $child->getLiteral(),
                default => self::inline($child),
            };
        }

        return $text;
    }

    private static function link(Link $link): string
    {
        $label = self::inline($link);
        $address = $link->getUrl();

        return $address === '' || in_array($address, [$label, 'mailto:'.$label, 'http://'.$label, 'https://'.$label], true)
            ? $label
            : ($label === '' ? $address : $label.' ('.$address.')');
    }
}
