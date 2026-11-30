<?php

namespace App\Services\Agent;

use App\Models\ChatMessage;

/**
 * Extracts fenced code blocks (e.g. ```html ... ```) from assistant messages so the
 * split-panel Code Visualizer can render them with syntax highlighting.
 */
class CodeBlockExtractor
{
    public function __construct(
        private readonly SyntaxHighlighter $highlighter,
    ) {
    }

    /**
     * Extract all fenced code blocks from assistant messages in chronological order.
     *
     * @param  iterable<int, ChatMessage>  $messages
     * @return list<array{
     *     id: string,
     *     message_id: int,
     *     index: int,
     *     language: string,
     *     filename: string,
     *     code: string,
     *     lines: int,
     *     highlighted_html: string,
     *     created_at: ?string,
     * }>
     */
    public function extractFromMessages(iterable $messages): array
    {
        $blocks = [];
        $sequence = 0;

        foreach ($messages as $message) {
            if ($message->role !== 'assistant' || trim((string) $message->isi) === '') {
                continue;
            }

            foreach ($this->extractFromText($message->isi) as $localIndex => $rawBlock) {
                $sequence++;
                $language = $this->highlighter->normalizeLanguage($rawBlock['language']);
                $code = $rawBlock['code'];
                $lineCount = substr_count(str_replace(["\r\n", "\r"], "\n", $code), "\n") + 1;

                $blocks[] = [
                    'id' => "msg-{$message->id}-block-{$localIndex}",
                    'message_id' => $message->id,
                    'index' => $sequence,
                    'language' => $language,
                    'filename' => $this->filenameFor($language, $sequence),
                    'code' => $code,
                    'lines' => $lineCount,
                    'highlighted_html' => $this->highlighter->highlight($code, $language),
                    'created_at' => $message->created_at?->format('H:i:s'),
                ];
            }
        }

        return $blocks;
    }

    /**
     * Extract raw fenced code blocks from a markdown string.
     *
     * @return list<array{language: string, code: string}>
     */
    public function extractFromText(string $markdown): array
    {
        if (! str_contains($markdown, '```')) {
            return [];
        }

        $pattern = '/```([a-zA-Z0-9_+-]*)[ \t]*\r?\n([\s\S]*?)\r?\n?[ \t]*```/';
        $found = preg_match_all($pattern, $markdown, $matches, PREG_SET_ORDER);

        if ($found === false || $found === 0) {
            return [];
        }

        $blocks = [];

        foreach ($matches as $match) {
            $code = rtrim($match[2], "\r\n");

            if (trim($code) === '') {
                continue;
            }

            $blocks[] = [
                'language' => strtolower(trim($match[1])),
                'code' => $code,
            ];
        }

        return $blocks;
    }

    private function filenameFor(string $language, int $sequence): string
    {
        $extension = match ($language) {
            'html', 'blade' => 'html',
            'php' => 'php',
            'json' => 'json',
            'javascript' => 'js',
            'typescript' => 'ts',
            'css' => 'css',
            'sql' => 'sql',
            'bash' => 'sh',
            'python' => 'py',
            'yaml' => 'yml',
            'xml' => 'xml',
            'http', 'conf', 'nginx', 'apache' => 'http',
            default => 'txt',
        };

        return "remediation-{$sequence}.{$extension}";
    }
}
