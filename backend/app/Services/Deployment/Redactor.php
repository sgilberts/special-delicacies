<?php

namespace App\Services\Deployment;

/**
 * Remove anything that could carry a credential out of captured command
 * output before it reaches an operation record, a log or the browser.
 */
final class Redactor
{
    /** URLs that embed a user:password pair, e.g. a tokenised clone URL. */
    public static function url(string $url): string
    {
        return (string) preg_replace('#^(https?://)[^/@\s]+@#i', '$1***@', $url);
    }

    public static function clean(string $output): string
    {
        $clean = (string) preg_replace('#(https?://)[^/@\s]+@#i', '$1***@', $output);
        $clean = (string) preg_replace(
            '/(password|passwd|secret|token|api[_-]?key|authorization)\s*[:=]\s*\S+/i',
            '$1=[redacted]',
            $clean,
        );
        $clean = (string) preg_replace('/gh[pousr]_[A-Za-z0-9]{16,}/', '[redacted]', $clean);

        return mb_substr($clean, 0, 12000);
    }
}
