<?php

namespace App\Services\Agent;

/**
 * Zero-dependency, XSS-safe syntax highlighter for fenced code blocks emitted by the AI agent.
 *
 * Every byte of raw source code is passed through `e()` exactly once before being wrapped
 * in `<span class="tok-*">` elements, so untrusted LLM snippets can never inject raw HTML.
 */
class SyntaxHighlighter
{
    public function highlight(string $code, string $language = 'text'): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $code);
        $lang = $this->normalizeLanguage($language);

        return match ($lang) {
            'html', 'xml', 'blade', 'svg' => $this->highlightMarkup($normalized),
            'json' => $this->highlightJson($normalized),
            'http', 'conf', 'nginx', 'apache' => $this->highlightHttp($normalized),
            'php', 'javascript', 'typescript', 'css', 'sql', 'bash', 'python', 'yaml' => $this->highlightCode($normalized, $lang),
            default => e($normalized),
        };
    }

    public function normalizeLanguage(string $language): string
    {
        $clean = strtolower(trim($language));

        return match ($clean) {
            '', 'txt', 'plain', 'plaintext' => 'text',
            'htm' => 'html',
            'js', 'mjs', 'cjs' => 'javascript',
            'ts', 'tsx' => 'typescript',
            'sh', 'shell', 'zsh', 'powershell', 'ps1' => 'bash',
            'py' => 'python',
            'yml' => 'yaml',
            'headers', 'header', 'config', 'htaccess' => 'http',
            default => $clean,
        };
    }

    private function highlightMarkup(string $code): string
    {
        $pattern = '/(?<comment><!--[\s\S]*?-->)|(?<blade>@[a-zA-Z_][a-zA-Z0-9_]*)|(?<tag><\/?[a-zA-Z][a-zA-Z0-9:-]*(?:\s+[^<>]*?)?\/?>)/';

        return $this->tokenize($code, $pattern, function (array $match): string {
            if (($match['comment'][0] ?? '') !== '') {
                return $this->span('comment', $match['comment'][0]);
            }

            if (($match['blade'][0] ?? '') !== '') {
                return $this->span('kw', $match['blade'][0]);
            }

            return $this->highlightHtmlTag($match['tag'][0]);
        });
    }

    private function highlightHtmlTag(string $tag): string
    {
        $pattern = '/^(?<open><\/?[a-zA-Z][a-zA-Z0-9:-]*)(?<rest>[\s\S]*?)(?<close>\/?>)$/';

        if (! preg_match($pattern, $tag, $parts)) {
            return e($tag);
        }

        $rest = $this->tokenize(
            $parts['rest'],
            '/(?<attr>[a-zA-Z_:@-][a-zA-Z0-9_.:@-]*)(?<eq>\s*=\s*)(?<val>"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+)/',
            fn (array $m): string => $this->span('attr', $m['attr'][0]).e($m['eq'][0]).$this->span('str', $m['val'][0])
        );

        return $this->span('tag', $parts['open']).$rest.$this->span('tag', $parts['close']);
    }

    private function highlightJson(string $code): string
    {
        $pattern = '/(?<key>"(?:\\\\.|[^"\\\\])*"(?=\s*:))|(?<str>"(?:\\\\.|[^"\\\\])*")|(?<kw>\b(?:true|false|null)\b)|(?<num>-?\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b)/';

        return $this->tokenize($code, $pattern, function (array $match): string {
            return match (true) {
                ($match['key'][0] ?? '') !== '' => $this->span('key', $match['key'][0]),
                ($match['str'][0] ?? '') !== '' => $this->span('str', $match['str'][0]),
                ($match['kw'][0] ?? '') !== '' => $this->span('kw', $match['kw'][0]),
                default => $this->span('num', $match['num'][0]),
            };
        });
    }

    private function highlightHttp(string $code): string
    {
        $lines = explode("\n", $code);
        $rendered = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*#.*$/', $line)) {
                $rendered[] = $this->span('comment', $line);

                continue;
            }

            if (preg_match('/^(?<proto>HTTP\/[0-9.]+)\s+(?<status>\d{3})(?<rest>.*)$/', $line, $m)) {
                $rendered[] = $this->span('kw', $m['proto']).' '.$this->span('num', $m['status']).e($m['rest']);

                continue;
            }

            if (preg_match('/^(?<method>GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\s+(?<path>\S+)(?<rest>.*)$/', $line, $m)) {
                $rendered[] = $this->span('kw', $m['method']).' '.$this->span('str', $m['path']).e($m['rest']);

                continue;
            }

            if (preg_match('/^(?<name>[A-Za-z0-9_-]+)(?<sep>:\s*)(?<val>.*)$/', $line, $m)) {
                $rendered[] = $this->span('key', $m['name']).e($m['sep']).$this->span('str', $m['val']);

                continue;
            }

            $rendered[] = e($line);
        }

        return implode("\n", $rendered);
    }

    private function highlightCode(string $code, string $lang): string
    {
        $keywords = match ($lang) {
            'php' => 'namespace|use|class|interface|trait|enum|extends|implements|public|protected|private|static|readonly|final|abstract|function|fn|return|if|elseif|else|switch|match|case|default|for|foreach|while|try|catch|finally|throw|new|true|false|null|array|string|int|float|bool|void|mixed|const',
            'javascript', 'typescript' => 'const|let|var|function|async|await|return|if|else|switch|case|default|for|while|try|catch|finally|throw|new|class|extends|import|export|from|true|false|null|undefined|typeof|interface|type',
            'sql' => 'SELECT|FROM|WHERE|JOIN|LEFT|RIGHT|INNER|OUTER|ON|INSERT|INTO|VALUES|UPDATE|SET|DELETE|CREATE|TABLE|ALTER|DROP|ORDER|BY|GROUP|HAVING|LIMIT|AS|AND|OR|NOT|IN|IS|NULL|DESC|ASC',
            'bash' => 'if|then|else|elif|fi|for|in|do|done|while|case|esac|export|local|return|exit|curl|nmap|php|artisan|composer|npm|git|sudo',
            'python' => 'def|class|import|from|as|return|if|elif|else|for|while|in|try|except|finally|raise|with|True|False|None|and|or|not|async|await',
            'css' => 'important|media|keyframes|layer|apply|from|to|none|auto|block|flex|grid|inline|solid|transparent',
            'yaml' => 'true|false|null|yes|no',
            default => 'if|else|return|true|false|null',
        };

        $flags = $lang === 'sql' ? 'i' : '';

        $pattern = '/(?<comment>\/\*[\s\S]*?\*\/|\/\/[^\n]*|#[^\n]*)|'
            .'(?<str>"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|`(?:\\\\.|[^`\\\\])*`)|'
            .'(?<var>\$[a-zA-Z_][a-zA-Z0-9_]*)|'
            .'(?<kw>\b(?:'.$keywords.')\b)|'
            .'(?<num>\b\d+(?:\.\d+)?\b)/'.$flags;

        return $this->tokenize($code, $pattern, function (array $match): string {
            return match (true) {
                ($match['comment'][0] ?? '') !== '' => $this->span('comment', $match['comment'][0]),
                ($match['str'][0] ?? '') !== '' => $this->span('str', $match['str'][0]),
                ($match['var'][0] ?? '') !== '' => $this->span('var', $match['var'][0]),
                ($match['kw'][0] ?? '') !== '' => $this->span('kw', $match['kw'][0]),
                default => $this->span('num', $match['num'][0]),
            };
        });
    }

    /**
     * Single-pass tokenizer that escapes every unmatched slice and delegates matched tokens.
     *
     * @param  callable(array<string|int, array{0: string, 1: int}>): string  $formatter
     */
    private function tokenize(string $input, string $pattern, callable $formatter): string
    {
        if ($input === '') {
            return '';
        }

        $count = preg_match_all($pattern, $input, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        if ($count === false || $count === 0) {
            return e($input);
        }

        $output = '';
        $offset = 0;

        foreach ($matches as $match) {
            [$fullMatch, $position] = $match[0];

            if ($position > $offset) {
                $output .= e(substr($input, $offset, $position - $offset));
            }

            $output .= $formatter($match);
            $offset = $position + strlen($fullMatch);
        }

        if ($offset < strlen($input)) {
            $output .= e(substr($input, $offset));
        }

        return $output;
    }

    private function span(string $tokenType, string $raw): string
    {
        return '<span class="tok-'.$tokenType.'">'.e($raw).'</span>';
    }
}
