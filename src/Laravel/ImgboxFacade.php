<?php

declare(strict_types=1);

namespace Imgbox\Laravel;

use Illuminate\Support\Facades\Facade;
use Imgbox\Client;

/**
 * @method static array upload(string|array $images, array $options = [])
 * @method static array deleteGallery(string $galleryEditUrl, array $options = [])
 * @method static array updateComment(string $galleryEditUrl, array $options = [])
 * @method static array getImages(array $options)
 * @method static array getGalleries(array $options)
 * @method static array deleteImages(array $imagesUrl, array $options)
 * @method static void setLoggingEnabled(bool $enabled)
 *
 * @see Client
 */
final class ImgboxFacade extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
