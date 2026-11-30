<?php

declare(strict_types=1);

namespace Grav\Plugin\Shortcodes;

use Thunder\Shortcode\Shortcode\ShortcodeInterface;

class MicrolinkShortcode extends Shortcode
{
    public function init(): void
    {
        $this->shortcode->getHandlers()->add('microlink', function (ShortcodeInterface $shortcode): string {
            $url = trim((string) $shortcode->getParameter('url', ''));
            $label = trim((string) $shortcode->getContent());
            if ($url === '') {
                $url = $label;
            }
            if ($url === '') {
                return '';
            }

            if ($label === '') {
                $label = trim((string) $shortcode->getParameter('title', ''));
            }
            if ($label === '') {
                $label = $url;
            }

            return sprintf(
                '<p><a href="%s" class="microlink-preview" target="_blank" rel="noopener noreferrer">%s</a></p>',
                htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            );
        });
    }
}
