<?php
/**
 * Its2Pawan AI Builder — safe Markdown parser.
 *
 * markdown_to_html($md): string
 *
 * Safety model: the whole input is HTML-escaped FIRST, then Markdown syntax
 * is applied on the escaped text. Raw HTML in the source can therefore never
 * reach the page. Links are only rendered for http://, https:// and mailto:
 * URLs; anything else (javascript:, data:, protocol-relative, relative)
 * degrades to plain link text.
 *
 * Supported: ATX headings (# .. ######, with slug ids), paragraphs,
 * **bold**, __bold__, *italic*, _italic_, ~~strikethrough~~, `inline code`,
 * fenced code blocks (```lang), unordered/ordered lists, links, tables
 * (with column alignment), blockquotes and horizontal rules.
 * No Composer package needed.
 */

declare(strict_types=1);

function markdown_to_html(string $markdown): string
{
    $escaped = htmlspecialchars($markdown, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escaped = str_replace(["\r\n", "\r"], "\n", $escaped);
    return markdown_blocks($escaped);
}

/**
 * Block-level parsing on already-escaped text.
 */
function markdown_blocks(string $text): string
{
    $lines = explode("\n", $text);
    $html = [];
    $i = 0;
    $total = count($lines);

    while ($i < $total) {
        $line = $lines[$i];
        $trimmed = trim($line);

        if ($trimmed === '') {
            $i++;
            continue;
        }

        // Fenced code block ```lang ... ```
        if (preg_match('/^```([A-Za-z0-9_+.-]*)\s*$/', $trimmed, $m)) {
            $lang = $m[1];
            $code = [];
            $i++;
            while ($i < $total && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                $code[] = $lines[$i];
                $i++;
            }
            $i++; // closing fence (or EOF)
            $class = $lang !== '' ? ' class="language-' . $lang . '"' : '';
            $html[] = '<pre><code' . $class . '>'
                . implode("\n", $code) . "\n</code></pre>";
            continue;
        }

        // Heading # .. ######
        if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $trimmed, $m)) {
            $level = strlen($m[1]);
            $plain = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES, 'UTF-8'));
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($plain)), '-');
            $id = $slug !== '' ? ' id="' . $slug . '"' : '';
            $html[] = '<h' . $level . $id . '>' . markdown_inline($m[2]) . '</h' . $level . '>';
            $i++;
            continue;
        }

        // Horizontal rule --- / *** / ___
        if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', str_replace(' ', '', $trimmed))) {
            $html[] = '<hr>';
            $i++;
            continue;
        }

        // Blockquote: consecutive > lines, parsed recursively.
        if (str_starts_with($trimmed, '&gt;') || str_starts_with($trimmed, '>')) {
            $quote = [];
            while ($i < $total) {
                $current = trim($lines[$i]);
                if (str_starts_with($current, '&gt;')) {
                    $quote[] = ltrim(substr($current, 4));
                    $i++;
                } elseif (str_starts_with($current, '>')) {
                    $quote[] = ltrim(substr($current, 1));
                    $i++;
                } else {
                    break;
                }
            }
            $html[] = '<blockquote>' . markdown_blocks(implode("\n", $quote)) . '</blockquote>';
            continue;
        }

        // Table: header row + separator row (| --- | :---: | ---: |)
        if (str_contains($trimmed, '|')
            && $i + 1 < $total
            && markdown_is_table_separator(trim($lines[$i + 1]))) {
            $headers = markdown_table_cells($trimmed);
            $aligns = markdown_table_aligns(trim($lines[$i + 1]));
            $i += 2;

            $rows = [];
            while ($i < $total && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                $rows[] = markdown_table_cells(trim($lines[$i]));
                $i++;
            }

            $table = '<table><thead><tr>';
            foreach ($headers as $idx => $cell) {
                $table .= '<th' . markdown_align_attr($aligns[$idx] ?? '') . '>'
                    . markdown_inline($cell) . '</th>';
            }
            $table .= '</tr></thead>';
            if ($rows !== []) {
                $table .= '<tbody>';
                foreach ($rows as $row) {
                    $table .= '<tr>';
                    foreach ($headers as $idx => $unused) {
                        $table .= '<td' . markdown_align_attr($aligns[$idx] ?? '') . '>'
                            . markdown_inline($row[$idx] ?? '') . '</td>';
                    }
                    $table .= '</tr>';
                }
                $table .= '</tbody>';
            }
            $table .= '</table>';
            $html[] = $table;
            continue;
        }

        // Unordered list: - item / * item / + item
        if (preg_match('/^[-*+]\s+(.+)$/', $trimmed)) {
            $items = [];
            while ($i < $total && preg_match('/^[-*+]\s+(.+)$/', trim($lines[$i]), $m)) {
                $items[] = '<li>' . markdown_inline(trim($m[1])) . '</li>';
                $i++;
            }
            $html[] = '<ul>' . implode('', $items) . '</ul>';
            continue;
        }

        // Ordered list: 1. item / 1) item
        if (preg_match('/^\d+[.)]\s+(.+)$/', $trimmed)) {
            $items = [];
            while ($i < $total && preg_match('/^\d+[.)]\s+(.+)$/', trim($lines[$i]), $m)) {
                $items[] = '<li>' . markdown_inline(trim($m[1])) . '</li>';
                $i++;
            }
            $html[] = '<ol>' . implode('', $items) . '</ol>';
            continue;
        }

        // Paragraph: collect until a blank line or another block starts.
        $paragraph = [$trimmed];
        $i++;
        while ($i < $total) {
            $next = trim($lines[$i]);
            if ($next === ''
                || preg_match('/^#{1,6}\s+/', $next)
                || preg_match('/^```/', $next)
                || preg_match('/^[-*+]\s+/', $next)
                || preg_match('/^\d+[.)]\s+/', $next)
                || str_starts_with($next, '&gt;')
                || preg_match('/^(-{3,}|\*{3,}|_{3,})$/', str_replace(' ', '', $next))
                || (str_contains($next, '|')
                    && $i + 1 < $total
                    && markdown_is_table_separator(trim($lines[$i + 1])))) {
                break;
            }
            $paragraph[] = $next;
            $i++;
        }
        $html[] = '<p>' . markdown_inline(implode(' ', $paragraph)) . '</p>';
    }

    return implode("\n", $html);
}

/**
 * Inline parsing on already-escaped text: code spans, links, emphasis.
 */
function markdown_inline(string $text): string
{
    $placeholders = [];
    $stash = static function (string $html) use (&$placeholders): string {
        $key = "\x00MD" . count($placeholders) . "\x00";
        $placeholders[$key] = $html;
        return $key;
    };

    // Inline code first, so its contents are never re-interpreted.
    $text = (string) preg_replace_callback(
        '/`([^`]+)`/',
        static fn (array $m): string => $stash('<code>' . $m[1] . '</code>'),
        $text
    );

    // Links [text](url "optional title") — http/https/mailto only.
    $text = (string) preg_replace_callback(
        '/\[([^\]]+)\]\(\s*([^)\s]+)(?:\s+&quot;[^&]*&quot;)?\s*\)/',
        static function (array $m) use ($stash): string {
            $label = $m[1];
            $url = html_entity_decode(trim($m[2]), ENT_QUOTES, 'UTF-8');
            if (!preg_match('#^(https?://|mailto:)#i', $url)) {
                return $label; // unsafe/relative URL: keep the text only
            }
            $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $external = preg_match('#^https?://#i', $url)
                ? ' rel="noopener noreferrer" target="_blank"'
                : '';
            return $stash(
                '<a href="' . $href . '"' . $external . '>'
                . markdown_emphasis($label) . '</a>'
            );
        },
        $text
    );

    $text = markdown_emphasis($text);

    return strtr($text, $placeholders);
}

/** Bold / italic / strikethrough on escaped text (no code spans or links). */
function markdown_emphasis(string $text): string
{
    $text = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text);
    $text = (string) preg_replace('/__(.+?)__/s', '<strong>$1</strong>', $text);
    $text = (string) preg_replace('/~~(.+?)~~/s', '<del>$1</del>', $text);
    $text = (string) preg_replace('/(?<!\*)\*([^*\n]+?)\*(?!\*)/', '<em>$1</em>', $text);
    $text = (string) preg_replace('/(?<![A-Za-z0-9_])_([^_\n]+?)_(?![A-Za-z0-9_])/', '<em>$1</em>', $text);
    return $text;
}

/* ------------------------------------------------------------------- tables */

function markdown_is_table_separator(string $line): bool
{
    if (!str_contains($line, '-') || !str_contains($line, '|')) {
        return false;
    }
    foreach (markdown_table_cells($line) as $cell) {
        if (!preg_match('/^:?-{1,}:?$/', $cell)) {
            return false;
        }
    }
    return true;
}

/** Split a table row into trimmed cells (outer pipes optional). */
function markdown_table_cells(string $line): array
{
    $line = trim($line);
    if (str_starts_with($line, '|')) {
        $line = substr($line, 1);
    }
    if (str_ends_with($line, '|') && !str_ends_with($line, '\\|')) {
        $line = substr($line, 0, -1);
    }
    $cells = explode('|', str_replace('\\|', "\x00PIPE\x00", $line));
    return array_map(
        static fn (string $cell): string => trim(str_replace("\x00PIPE\x00", '|', $cell)),
        $cells
    );
}

/** Column alignments from the separator row: '', 'left', 'center', 'right'. */
function markdown_table_aligns(string $separator): array
{
    $aligns = [];
    foreach (markdown_table_cells($separator) as $cell) {
        $left = str_starts_with($cell, ':');
        $right = str_ends_with($cell, ':');
        $aligns[] = ($left && $right) ? 'center' : ($right ? 'right' : ($left ? 'left' : ''));
    }
    return $aligns;
}

function markdown_align_attr(string $align): string
{
    return $align === '' ? '' : ' style="text-align:' . $align . '"';
}
