<?php

namespace App\Controller;

use App\Media\MediaStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The images of the media store (RM3958): named by their content, so cached for a year. */
final class MediaController extends AbstractController
{
    #[Route('/media/{file}', name: 'media', requirements: ['file' => '[0-9a-f]{40}\.(webp|svg)'], methods: ['GET'])]
    public function show(string $file, MediaStore $store): Response
    {
        $path = $store->path($file) ?? throw $this->createNotFoundException();
        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => str_ends_with($file, '.svg') ? 'image/svg+xml' : 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
            // an SVG opened on its own runs nothing and loads nothing
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
        $response->setPublic()->setMaxAge(31536000)->setImmutable();

        return $response;
    }
}
