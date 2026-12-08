<?php

namespace App\Features\Cars\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * Vehicle image upload rules. MIME type is detected from file content (not the
 * client-supplied name or Content-Type); SVG is rejected by File::image().
 */
class UploadCarImageRequest extends FormRequest
{
    public const MAX_KILOBYTES = 2048;

    public const MAX_DIMENSION = 4000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'image' => [
                'required',
                File::image()
                    ->types(['jpg', 'jpeg', 'png', 'webp'])
                    ->max(self::MAX_KILOBYTES)
                    ->dimensions(
                        Rule::dimensions()
                            ->minWidth(200)->minHeight(120)
                            ->maxWidth(self::MAX_DIMENSION)->maxHeight(self::MAX_DIMENSION)
                    ),
            ],
        ];
    }
}
