<?php
declare(strict_types=1);

namespace SmsApp\Http;

use RuntimeException;

final class View
{
    public function __construct(private readonly string $directory)
    {
    }

    public function page(string $view, array $data = []): Response
    {
        $viewPath = $this->directory . DIRECTORY_SEPARATOR . $view . '.php';
        $layoutPath = $this->directory . DIRECTORY_SEPARATOR . 'layout.php';
        if (!is_file($viewPath) || !is_file($layoutPath)) {
            throw new RuntimeException('A page template is unavailable.');
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require $viewPath;
        $content = (string) ob_get_clean();
        ob_start();
        require $layoutPath;
        $html = (string) ob_get_clean();
        return Response::html($html);
    }
}
