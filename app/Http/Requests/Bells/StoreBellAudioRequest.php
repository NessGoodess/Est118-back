<?php

namespace App\Http\Requests\Bells;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

class StoreBellAudioRequest extends FormRequest
{
    /** Max upload size in kilobytes (20 MB). */
    public const MAX_KILOBYTES = 20480;

    public function authorize(): bool
    {
        return $this->user()?->can('manage bell schedule') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:120'],
            'file' => [
                'required',
                'file',
                'max:'.self::MAX_KILOBYTES,
                'mimetypes:audio/mpeg,audio/mp3,audio/wav,audio/x-wav,audio/wave,audio/x-pn-wav',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'file' => 'audio',
            'name' => 'nombre',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $maxMb = (int) (self::MAX_KILOBYTES / 1024);

        return [
            'file.uploaded' => "No se pudo cargar el audio. El archivo supera el límite del servidor o el envío se interrumpió. Máximo {$maxMb} MB en MP3 o WAV.",
            'file.max' => "El audio no debe superar {$maxMb} MB.",
            'file.mimetypes' => 'El audio debe ser MP3 o WAV.',
            'file.required' => 'Elige un archivo de audio.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $file = $this->file('file');
            if (! $file instanceof UploadedFile) {
                return;
            }
            if ($file->isValid()) {
                return;
            }
            if ($validator->errors()->has('file')) {
                return;
            }
            $validator->errors()->add(
                'file',
                'No se pudo cargar el audio (código '.$file->getError().'). Si pesa más de unos MB, sube el límite upload_max_filesize de PHP.'
            );
        });
    }
}
