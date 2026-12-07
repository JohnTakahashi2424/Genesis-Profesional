<?php

namespace App\Http\Controllers;

use App\Support\SafeFileResolver;

class ServirArchivosController extends Controller
{
    /**
     * Sirve archivos compilados de assets validados mediante SafeFileResolver.
     */
    public function asset($file)
    {
        return SafeFileResolver::serveAsset($file);
    }

    /**
     * Sirve archivos de almacenamiento público validados mediante SafeFileResolver.
     */
    public function storage($path)
    {
        return SafeFileResolver::serveStorage($path);
    }
}
