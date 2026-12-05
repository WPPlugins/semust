<?php
/**
 * An article of Sera's content calendar, as the site's own kind of content (Sera plan 11, part B13b):
 * pure rules, unit tested without WordPress. The WordPress side is SEMUST_Field_Article.
 *
 * The article comes from Semust's editor as HTML. It is read into a tree and written again from a
 * short list of elements, so nothing but text, headings, lists, tables, quotes, images, links and a
 * YouTube video can reach the site, and the block editor opens the post without "invalid block".
 * A site on the classic editor gets the same markup without the block comments.
 */
class SEMUST_Article_Rules {

    const MIN_TEXT    = 300;     // characters: less than that is no article
    const MAX_HTML    = 600000;  // bytes
    const MAX_TITLE   = 200;
    const MAX_EXCERPT = 500;

    /** Inline elements kept, with the attributes kept on each. */
    const INLINE = ['strong' => [], 'b' => [], 'em' => [], 'i' => [], 'code' => [], 'sub' => [], 'sup' => [], 's' => [], 'mark' => [], 'br' => [],
                    'a' => ['href', 'title', 'target', 'rel']];

    /** @return true|string true, or why the article is refused */
    public static function validate($title, array $ref) {
        if ($title === '') {
            return true; // "not published"
        }
        if (!is_string($title) || trim($title) !== $title || preg_match('/[<>]/', $title) || mb_strlen($title, 'UTF-8') > self::MAX_TITLE) {
            return 'invalid_value';
        }
        if (self::item($ref) === 0) {
            return 'invalid_ref';
        }
        $html = isset($ref['content']) ? $ref['content'] : null;
        if (!is_string($html) || strlen($html) > self::MAX_HTML) {
            return 'invalid_ref';
        }
        $text = preg_replace('/\s+/u', ' ', strip_tags($html));
        return mb_strlen(trim((string) $text), 'UTF-8') >= self::MIN_TEXT ? true : 'article_too_short';
    }

    /** The calendar item the article is, 0 when the ref names none. */
    public static function item(array $ref) {
        $v = isset($ref['item']) && is_scalar($ref['item']) ? (string) $ref['item'] : '';
        return preg_match('/^[1-9][0-9]{0,17}$/', $v) ? (int) $v : 0;
    }

    /** The content as the site's editor writes it. @return string '' when the HTML can't be read */
    public static function content($html, $blocks, $wp = null) {
        $root = self::tree($html);
        if ($root === null) {
            return '';
        }
        $out = self::children($root, (bool) $blocks, $wp);
        return implode($blocks ? "\n\n" : "\n", $out);
    }

    /** @return DOMElement|null */
    private static function tree($html) {
        if (!class_exists('DOMDocument')) {
            return null;
        }
        $doc = new DOMDocument();
        $was = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="utf-8"?><html><body><div id="semust-root">' . $html . '</div></body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($was);
        if (!$ok) {
            return null;
        }
        return $doc->getElementsByTagName('body')->item(0);
    }

    /** The blocks of an element, each a string of markup. */
    private static function children(DOMNode $el, $blocks, $wp) {
        $out = [];
        $loose = '';
        $flush = function () use (&$out, &$loose, $blocks) {
            $t = trim($loose);
            $loose = '';
            if (trim(strip_tags($t)) !== '') {
                $out[] = self::wrap('paragraph', '<p>' . $t . '</p>', $blocks);
            }
        };
        foreach ($el->childNodes as $n) {
            $tag = $n instanceof DOMElement ? strtolower($n->nodeName) : '';
            if ($n instanceof DOMText || isset(self::INLINE[$tag]) || $tag === 'span' || $tag === 'u') {
                $loose .= self::inline_node($n);
                continue;
            }
            if ($tag === '') {
                continue; // a comment
            }
            $flush();
            foreach (self::block($n, $tag, $blocks, $wp) as $b) {
                $out[] = $b;
            }
        }
        $flush();
        return $out;
    }

    /** @return string[] */
    private static function block(DOMElement $n, $tag, $blocks, $wp) {
        $new = SEMUST_Content_Section::wp_at_least('6.2', $wp);
        switch ($tag) {
            case 'p':
                // A picture or a video the editor put into a paragraph is a block of its own.
                $media = [];
                foreach (['img', 'iframe'] as $m) {
                    foreach (iterator_to_array($n->getElementsByTagName($m)) as $x) {
                        $media = array_merge($media, self::block($x, $m, $blocks, $wp));
                    }
                }
                $t = trim(self::inline($n));
                return trim(strip_tags($t)) === '' ? $media : array_merge([self::wrap('paragraph', '<p>' . $t . '</p>', $blocks)], $media);
            case 'h1': // the post's title is the page's H1
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $level = max(2, (int) $tag[1]);
                $t = trim(self::inline($n));
                if (trim(strip_tags($t)) === '') {
                    return [];
                }
                $id = preg_match('/^[A-Za-z0-9_-]{1,120}$/', $n->getAttribute('id')) ? ' id="' . $n->getAttribute('id') . '"' : '';
                $class = $blocks && $new ? ' class="wp-block-heading"' : '';
                return [self::wrap('heading', "<h{$level}{$class}{$id}>{$t}</h{$level}>", $blocks, $level === 2 ? '' : '{"level":' . $level . '}')];
            case 'ul':
            case 'ol':
                $l = self::items($n, $tag, $blocks, $wp);
                return $l === '' ? [] : [$l];
            case 'table':
                $t = self::table($n, $blocks);
                return $t === '' ? [] : [$t];
            case 'blockquote':
                $inner = self::children($n, $blocks, $wp);
                if (!$inner) {
                    return [];
                }
                return [self::wrap('quote', '<blockquote' . ($blocks ? ' class="wp-block-quote"' : '') . '>' . implode("\n\n", $inner) . '</blockquote>', $blocks)];
            case 'pre':
                $code = self::esc($n->textContent);
                return trim($code) === '' ? [] : [self::wrap('code', '<pre' . ($blocks ? ' class="wp-block-code"' : '') . '><code>' . $code . '</code></pre>', $blocks)];
            case 'hr':
                return [self::wrap('separator', '<hr' . ($blocks ? ' class="wp-block-separator has-alpha-channel-opacity"' : '') . '/>', $blocks)];
            case 'img':
                return self::image($n, '', $blocks);
            case 'figure':
                $img = $n->getElementsByTagName('img')->item(0);
                $cap = $n->getElementsByTagName('figcaption')->item(0);
                return $img ? self::image($img, $cap ? trim(self::inline($cap)) : '', $blocks) : self::children($n, $blocks, $wp);
            case 'iframe':
                // "youtube.com/embed/ID": the only frame an article may bring, as WordPress embeds it itself.
                if (!preg_match('#^(?:https?:)?//(?:www\.)?(?:youtube(?:-nocookie)?\.com/embed/|youtu\.be/)([A-Za-z0-9_-]{6,20})#', $n->getAttribute('src'), $m)) {
                    return [];
                }
                $u = 'https://www.youtube.com/watch?v=' . $m[1];
                return [$blocks ? '<!-- wp:embed {"url":"' . $u . '","type":"video","providerNameSlug":"youtube","responsive":true} -->' . "\n"
                    . '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . "\n" . $u . "\n" . "</div></figure>\n<!-- /wp:embed -->" : $u];
            case 'nav':
                return self::toc($n, $blocks, $wp);
            case 'script':
            case 'style':
            case 'noscript':
            case 'template':
            case 'form':
            case 'button':
            case 'input':
            case 'select':
            case 'textarea':
            case 'object':
            case 'embed':
            case 'svg':
            case 'video':
            case 'audio':
                return [];
        }
        return self::children($n, $blocks, $wp); // div, section, article… : what's in them
    }

    /** The table of contents: its title is a bold line, not an <h2> that would join the article's outline. */
    private static function toc(DOMElement $n, $blocks, $wp) {
        $out = [];
        foreach ($n->childNodes as $c) {
            if (!($c instanceof DOMElement)) {
                continue;
            }
            if (preg_match('/^h[1-6]$/i', $c->nodeName)) {
                $t = trim(self::esc($c->textContent));
                if ($t !== '') {
                    $out[] = self::wrap('paragraph', '<p><strong>' . $t . '</strong></p>', $blocks);
                }
                continue;
            }
            $out = array_merge($out, self::block($c, strtolower($c->nodeName), $blocks, $wp));
        }
        return $out;
    }

    private static function items(DOMElement $n, $tag, $blocks, $wp) {
        $li = [];
        $own = $blocks && SEMUST_Content_Section::wp_at_least('6.1', $wp);
        foreach ($n->childNodes as $c) {
            if (!($c instanceof DOMElement) || strtolower($c->nodeName) !== 'li') {
                continue;
            }
            $text = [];
            $line = '';
            $nested = '';
            foreach ($c->childNodes as $x) {
                $t = $x instanceof DOMElement ? strtolower($x->nodeName) : '';
                if ($t === 'ul' || $t === 'ol') {
                    $nested .= self::items($x, $t, $blocks, $wp);
                } elseif ($t === 'p' || $t === 'div') {
                    $text[] = trim($line);
                    $text[] = trim(self::inline($x));
                    $line = '';
                } else {
                    $line .= self::inline_node($x);
                }
            }
            $text[] = trim($line);
            $t = implode('<br>', array_values(array_filter($text, 'strlen')));
            if ($t === '' && $nested === '') {
                continue;
            }
            $li[] = $own ? "<!-- wp:list-item -->\n<li>" . $t . $nested . "</li>\n<!-- /wp:list-item -->" : '<li>' . $t . $nested . '</li>';
        }
        if (!$li) {
            return '';
        }
        $html = "<{$tag}" . ($blocks && SEMUST_Content_Section::wp_at_least('6.6', $wp) ? ' class="wp-block-list"' : '') . '>' . implode($own ? "\n\n" : ($blocks ? '' : "\n"), $li) . "</{$tag}>";
        return self::wrap('list', $html, $blocks, $tag === 'ol' ? '{"ordered":true}' : '');
    }

    private static function table(DOMElement $n, $blocks) {
        $head = [];
        $body = [];
        $width = 0;
        foreach (iterator_to_array($n->getElementsByTagName('tr')) as $i => $tr) {
            $row = [];
            $heads = 0;
            foreach ($tr->childNodes as $c) {
                $t = $c instanceof DOMElement ? strtolower($c->nodeName) : '';
                if ($t !== 'td' && $t !== 'th') {
                    continue;
                }
                $heads += $t === 'th' ? 1 : 0;
                $parts = [];
                $line = '';
                foreach ($c->childNodes as $x) {
                    if ($x instanceof DOMElement && in_array(strtolower($x->nodeName), ['p', 'div', 'ul', 'ol', 'li'], true)) {
                        $parts[] = trim($line);
                        $parts[] = trim(self::inline($x));
                        $line = '';
                    } else {
                        $line .= self::inline_node($x);
                    }
                }
                $parts[] = trim($line);
                $row[] = implode('<br>', array_values(array_filter($parts, 'strlen')));
            }
            if (!$row) {
                continue;
            }
            $width = max($width, count($row));
            if ($i === 0 && $heads === count($row)) {
                $head = $row;
            } else {
                $body[] = $row;
            }
        }
        if (!$body) {
            return '';
        }
        $tr = function (array $row, $cell) use ($width) {
            $out = '<tr>';
            for ($i = 0; $i < $width; $i++) {
                $out .= "<{$cell}>" . (isset($row[$i]) ? $row[$i] : '') . "</{$cell}>";
            }
            return $out . '</tr>';
        };
        $html = '<table>' . ($head ? '<thead>' . $tr($head, 'th') . '</thead>' : '') . '<tbody>';
        foreach ($body as $row) {
            $html .= $tr($row, 'td');
        }
        $html .= '</tbody></table>';
        // hasFixedLayout said out loud: its default changed in WordPress 6.6.
        return self::wrap('table', $blocks ? '<figure class="wp-block-table">' . $html . '</figure>' : $html, $blocks, '{"hasFixedLayout":false}');
    }

    private static function image(DOMElement $img, $caption, $blocks) {
        $src = $img->getAttribute('src');
        if (preg_match('#^https?://[^\s"<>]+$#i', $src) !== 1) {
            return [];
        }
        $tag = '<img src="' . self::attr($src) . '" alt="' . self::attr($img->getAttribute('alt')) . '"/>';
        if (!$blocks) {
            return [$caption === '' ? $tag : '<figure>' . $tag . '<figcaption>' . $caption . '</figcaption></figure>'];
        }
        $cap = $caption === '' ? '' : '<figcaption class="wp-element-caption">' . $caption . '</figcaption>';
        return [self::wrap('image', '<figure class="wp-block-image">' . $tag . $cap . '</figure>', true)];
    }

    private static function wrap($block, $html, $blocks, $attrs = '') {
        return $blocks ? "<!-- wp:{$block}" . ($attrs === '' ? '' : ' ' . $attrs) . " -->\n{$html}\n<!-- /wp:{$block} -->" : $html;
    }

    /** An element's text with the inline markup that is kept. */
    private static function inline(DOMNode $el) {
        $out = '';
        foreach ($el->childNodes as $n) {
            $out .= self::inline_node($n);
        }
        return preg_replace('/\s+/u', ' ', $out);
    }

    private static function inline_node(DOMNode $n) {
        if ($n instanceof DOMText) {
            return self::esc(preg_replace('/\s+/u', ' ', $n->nodeValue));
        }
        if (!($n instanceof DOMElement)) {
            return '';
        }
        $tag = strtolower($n->nodeName);
        if (in_array($tag, ['script', 'style', 'iframe', 'img', 'svg', 'form', 'button', 'input', 'textarea', 'select', 'noscript', 'template', 'object'], true)) {
            return '';
        }
        $inner = self::inline($n);
        if (!isset(self::INLINE[$tag])) {
            return $inner;
        }
        if ($tag === 'br') {
            return '<br>';
        }
        $attrs = '';
        if ($tag === 'a') {
            $href = trim($n->getAttribute('href'));
            if (preg_match('#^(https?://|/(?!/)|\#|mailto:|tel:)[^\s"<>]*$#i', $href) !== 1) {
                return $inner; // javascript:, data: and the like: the words stay
            }
        }
        foreach (self::INLINE[$tag] as $a) {
            $v = trim($n->getAttribute($a));
            if ($v === '' || ($a === 'target' && $v !== '_blank') || ($a === 'rel' && preg_match('/^[a-z ]+$/', $v) !== 1)) {
                continue;
            }
            $attrs .= " {$a}=\"" . self::attr($v) . '"';
        }
        return trim($inner) === '' ? $inner : "<{$tag}{$attrs}>{$inner}</{$tag}>";
    }

    private static function esc($t) {
        // "[" could open a shortcode of any plugin: an article's text is only text.
        return str_replace(['[', ']'], ['&#91;', '&#93;'], htmlspecialchars((string) $t, ENT_NOQUOTES, 'UTF-8'));
    }

    private static function attr($t) {
        return str_replace(['[', ']'], ['&#91;', '&#93;'], htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'));
    }
}
