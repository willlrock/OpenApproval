<?php

namespace App\Services;

use InvalidArgumentException;

/** Split trusted formatting without splitting escaped user text or HTML tags. */
class TelegramHtmlMessage
{
    private const TAGS = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'code', 'pre', 'blockquote', 'tg-spoiler'];

    /** @return list<string> */
    public function pages(string $html): array
    {
        $tokens = preg_split('/(<[^>]*>|&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);)/iu', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            throw new InvalidArgumentException('Invalid Telegram message encoding.');
        }
        $pages = [];
        $page = '';
        $pageUnits = 0;
        $stack = [];
        foreach ($tokens as $token) {
            if (str_starts_with($token, '<')) {
                if (! preg_match('/^<(\/?)([a-z-]+)>$/iD', $token, $match)
                    || ! in_array(strtolower($match[2]), self::TAGS, true)) {
                    throw new InvalidArgumentException('Unsupported Telegram message markup.');
                }
                $name = strtolower($match[2]);
                $nextStack = $stack;
                if ($match[1] === '/') {
                    if (array_pop($nextStack) !== $name) {
                        throw new InvalidArgumentException('Unbalanced Telegram message markup.');
                    }
                } else {
                    $nextStack[] = $name;
                    if (count($nextStack) > 16) {
                        throw new InvalidArgumentException('Telegram message markup is too deeply nested.');
                    }
                }
                $this->append($token, $nextStack, $stack, $page, $pages, $pageUnits);
                $stack = $nextStack;
            } elseif (str_starts_with($token, '&') && str_ends_with($token, ';')) {
                if (html_entity_decode($token, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $token) {
                    throw new InvalidArgumentException('Invalid Telegram message entity.');
                }
                $this->append($token, $stack, $stack, $page, $pages, $pageUnits);
            } else {
                if (strpbrk($token, '<>&') !== false) {
                    throw new InvalidArgumentException('Telegram message text must be escaped.');
                }
                foreach (mb_str_split($token) as $character) {
                    $this->append($character, $stack, $stack, $page, $pages, $pageUnits);
                }
            }
        }
        if ($stack !== []) {
            throw new InvalidArgumentException('Unbalanced Telegram message markup.');
        }
        if ($page !== '') {
            $pages[] = $page;
        }

        return $pages;
    }

    private function append(string $token, array $nextStack, array $stack, string &$page, array &$pages, int &$pageUnits): void
    {
        // Count raw UTF-16 units as a conservative bound. This includes entity
        // spelling and closing tags, safely below Telegram's 4096 visible units.
        $tokenUnits = $this->units($token);
        $closingUnits = $this->units($this->closing($nextStack));
        if ($pageUnits + $tokenUnits + $closingUnits > 2000) {
            $pages[] = $page.$this->closing($stack);
            $page = implode('', array_map(fn ($tag) => '<'.$tag.'>', $stack));
            $pageUnits = $this->units($page);
        }
        if ($pageUnits + $tokenUnits + $closingUnits > 2000) {
            throw new InvalidArgumentException('Telegram message fragment is too large.');
        }
        $page .= $token;
        $pageUnits += $tokenUnits;
    }

    private function closing(array $stack): string
    {
        return implode('', array_map(fn ($tag) => '</'.$tag.'>', array_reverse($stack)));
    }

    private function units(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
