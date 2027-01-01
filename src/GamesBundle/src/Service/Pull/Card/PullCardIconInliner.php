<?php

namespace App\GamesBundle\Service\Pull\Card;

use App\GamesBundle\Service\PullItemIconUrlBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Pull item icons as data URIs, so that the card renders without any network access: the resized icon is taken
 * from the LiipImagine cache, which PullImageWarmup fills.
 */
class PullCardIconInliner
{
    public function __construct(
        #[Autowire('%games.liip_web_root%')]
        private readonly string $webRoot,
    ) {
    }

    /**
     * @return ?string null when the icon is not made yet (the card shows a placeholder)
     */
    public function dataUri(string $iconPath): ?string
    {
        // Layout of the web_path resolver: <web root>/media/cache/<filter>/<path>
        $file = sprintf('%s/media/cache/%s/%s', $this->webRoot, PullItemIconUrlBuilder::FILTER_NAME, ltrim($iconPath, '/'));
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false || $content === '') {
            return null;
        }

        $mimeType = new \finfo(FILEINFO_MIME_TYPE)->buffer($content) ?: 'image/webp';

        return sprintf('data:%s;base64,%s', $mimeType, base64_encode($content));
    }
}
