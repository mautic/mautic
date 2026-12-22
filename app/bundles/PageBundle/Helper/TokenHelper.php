<?php

namespace Mautic\PageBundle\Helper;

use Mautic\PageBundle\Model\PageModel;

final readonly class TokenHelper
{
    private const string REGEX = '/{pagelink=(.*?)}/';

    public function __construct(
        private PageModel $model,
    ) {
    }

    public function findPageTokens(string $content, array $clickthrough = []): array
    {
        preg_match_all(self::REGEX, $content, $matches);

        $tokens = [];
        if (!empty($matches[1])) {
            foreach ($matches[1] as $key => $pageId) {
                $token = $matches[0][$key];
                if (!empty($tokens[$token])) {
                    continue;
                }

                $page = $this->model->getEntity($pageId);

                if (!$page) {
                    continue;
                }

                $tokens[$token] = $this->model->generateUrl($page, true, $clickthrough);
            }

            unset($matches);
        }

        return $tokens;
    }
}
