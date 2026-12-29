<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\HtmlString;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\{BlockQuote, Heading, ListItem};
use League\CommonMark\Extension\CommonMark\Node\Inline\{Image, Link};
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\Table\{Table, TableCell};
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;
use YousefAman\FeedbackBoard\Models\FeedbackAttachment;

/**
 * Renders the Markdown of a person's editor and of the AI assistant (a runner's analysis, an AI reply).
 * Raw HTML is escaped; only an http(s) or mailto link stays a link, and it opens in a new tab
 * without a referrer. An image is drawn when it is a file of the text itself (InlineImages); any other
 * becomes its alt text, so nothing is loaded from elsewhere.
 * Each block takes its direction from its own text, and code stays left to right.
 */
final class Markdown
{
    /** Longer text is shown plain: formatting it costs time and memory on every render. */
    private const MAX_CHARS = 20000;

    private static ?MarkdownConverter $converter = null;

    /** @var array<string, FeedbackAttachment> the images of the text that is being rendered */
    private static array $images = [];

    /** @param  iterable<FeedbackAttachment>  $attachments  the files of this text */
    public static function html(string $markdown, iterable $attachments = []): HtmlString
    {
        if (mb_strlen($markdown) > self::MAX_CHARS) {
            return new HtmlString('<p dir="auto">'.nl2br(e($markdown), false).'</p>');
        }

        self::$images = InlineImages::of($attachments);

        try {
            $html = self::converter()->convert($markdown)->getContent();
        } finally {
            self::$images = [];
        }

        // A code block's attributes go on its <code>, so <pre> gets its direction here. The converter
        // wrote every tag (the text's own < is escaped), so this only adds an attribute.
        return new HtmlString((string) preg_replace('/<pre(?=[\s>])/', '<pre dir="ltr"', $html));
    }

    private static function converter(): MarkdownConverter
    {
        if (self::$converter !== null) {
            return self::$converter;
        }

        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'renderer' => ['soft_break' => "<br>\n"],
            'external_link' => [
                'internal_hosts' => [],
                'open_in_new_window' => true,
                'nofollow' => 'external',
                'noopener' => 'external',
                'noreferrer' => 'external',
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $environment->addInlineParser(new Autolinks(), 10); // before the library's own
        $environment->addExtension(new ExternalLinkExtension());
        $environment->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event): void {
            $images = $nodes = [];

            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Image && ($attachment = self::$images[InlineImages::key($node->getUrl()) ?? ''] ?? null) !== null) {
                    $images[] = [$node, $attachment];
                } elseif ($node instanceof Image || ($node instanceof Link && ! self::allowed($node->getUrl()))) {
                    $nodes[] = $node;
                }

                self::direct($node);
            }

            foreach ($nodes as $node) {
                self::unwrap($node);
            }

            foreach ($images as [$image, $attachment]) {
                self::draw($image, $attachment);
            }
        });

        return self::$converter = new MarkdownConverter($environment);
    }

    /** Gives an image of the text its address, and a link that opens it in full, unless it is in a link already. */
    private static function draw(Image $image, FeedbackAttachment $attachment): void
    {
        $image->setUrl($attachment->url());
        $image->setTitle(null);
        $image->data->set('attributes', ['class' => 'fb-md__image', 'loading' => 'lazy']);

        for ($node = $image->parent(); $node !== null; $node = $node->parent()) {
            if ($node instanceof Link) {
                return;
            }
        }

        $link = new Link($attachment->url());
        $link->data->set('attributes', ['class' => 'fb-md__zoom']);
        $image->replaceWith($link);
        $link->appendChild($image);
    }

    /**
     * A mailto link, or an http(s) one that names a site: "https:/admin" or "https:///x" would
     * resolve against the app's own address. A relative one is dropped too: the assistant means a
     * file in its repository.
     */
    private static function allowed(string $url): bool
    {
        if (preg_match('/^mailto:/i', $url) === 1) {
            return true;
        }

        return preg_match('#^https?://[^/?\#\s]#i', $url) === 1 && filled(parse_url($url, PHP_URL_HOST));
    }

    /**
     * Gives each block dir="auto", so it takes its direction from its own text. A paragraph in a list
     * item or a quote gets none: dir="auto" skips text inside elements with their own dir, so the
     * item or quote reads it. A table gets the direction of its first letter, as dir="auto" would
     * give it if its cells had none: its columns run that way, whatever the page around it. A task
     * list item is marked: its checkbox replaces the bullet (the stylesheet cannot use :has()).
     */
    private static function direct(Node $node): void
    {
        $inItem = $node instanceof Paragraph && ($node->parent() instanceof ListItem || $node->parent() instanceof BlockQuote);

        if (! $inItem && ($node instanceof Paragraph || $node instanceof Heading || $node instanceof ListItem || $node instanceof BlockQuote || $node instanceof TableCell)) {
            $node->data->set('attributes/dir', 'auto');
        }

        if ($node instanceof Table && ($direction = self::direction($node)) !== null) {
            $node->data->set('attributes/dir', $direction);
        }

        if ($node instanceof ListItem && $node->firstChild()?->firstChild() instanceof TaskListItemMarker) {
            $node->data->append('attributes/class', 'fb-md__task');
        }
    }

    /**
     * rtl or ltr from the first letter in a node's text; null when it has none. Letters of the
     * right-to-left scripts (Hebrew, Arabic, Syriac, Thaana, NKo and their neighbours) are rtl.
     */
    private static function direction(Node $node): ?string
    {
        foreach ($node->iterator() as $child) {
            if ($child instanceof StringContainerInterface && preg_match('/\p{L}/u', $child->getLiteral(), $letter) === 1) {
                return preg_match('/^[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFC}\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}]$/u', $letter[0]) === 1 ? 'rtl' : 'ltr';
            }
        }

        return null;
    }

    /** Puts a node's children (an image's alt text, a link's label) in its place. */
    private static function unwrap(Node $node): void
    {
        foreach ($node->children() as $child) {
            $node->insertBefore($child);
        }

        $node->detach();
    }
}
