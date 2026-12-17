<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mk\Director\Enums\MkMediaKind;
use Mk\Director\Models\MkMedia;
use Mk\Director\Tests\Concerns\UsesDatabase;
use Mk\Director\Tests\TestCase;
use Mk\Director\Traits\HasMkMedia;

uses(TestCase::class, UsesDatabase::class);

/**
 * `HasMkMedia::attachUploadedFile()` — el pipeline de subida.
 *
 * 🔴 ARCHIVO APARTE DE `HasMkMediaTest`, Y NO POR PROLIJIDAD.
 * Ese archivo reemplaza el binding `filesystem` por un stub que REGISTRA los
 * deletes, que es lo correcto para lo que testea. Acá hace falta lo contrario:
 * un disk local de VERDAD (el que arma `MkLaravelTestCase` en un directorio
 * temporal). Convivir en el mismo archivo significaría que el `beforeEach` de
 * uno rompa al otro.
 *
 * Y el disk real es el punto. Un mock de `Storage` confirma que LLAMAMOS a
 * `put`, no que el archivo haya quedado guardado. Justo la mitad del método
 * que puede fallar —el path que devuelve `store()`, el contenido que después
 * hay que releer para medir la imagen— quedaría sin verificar.
 */
class UploadOwner extends EloquentModel
{
    use HasMkMedia;

    protected $table = 'upload_owners';

    public $timestamps = false;

    protected $guarded = [];
}

beforeEach(function () {
    $this->setUpDatabase();
    $this->runPackageMigration('2026_07_19_000001_create_mk_media_table.php');

    Schema::create('upload_owners', function (Blueprint $table): void {
        $table->id();
    });

    // Sin disk explícito se guarda en el del rol `public` (MkStorage): acá, el
    // disk local REAL del test case.
    config()->set('mk_director.storage.public_disk', 'local');
});

afterEach(function () {
    // El disk es un directorio temporal por proceso: se limpia para que una
    // corrida no herede archivos de la anterior.
    Storage::disk('local')->deleteDirectory('gallery');
    Storage::disk('local')->deleteDirectory('cover');
    Storage::disk('local')->deleteDirectory('default');
});

// ─── attachUploadedFile(): el pipeline de subida ──────────────────────────────

/**
 * Estos tests corren contra un disk local REAL (directorio temporal, ver
 * `MkLaravelTestCase`), no contra un mock de la facade.
 *
 * 🔴 Y ES DELIBERADO. Un mock de `Storage` confirma que LLAMAMOS a `put`, no
 * que el archivo haya quedado en el disk. Justo la mitad del método que puede
 * fallar —el path que devuelve `store()`, el contenido que después hay que
 * releer para medir la imagen— queda sin verificar. Con un disk real, si el
 * archivo no está, el test se cae.
 */
test('guarda el archivo y deduce kind Image del MIME', function () {
    $owner = UploadOwner::create([]);

    $file = UploadedFile::fake()->image('foto.jpg', 120, 80);
    $media = $owner->attachUploadedFile($file, 'gallery');

    expect($media->kind)->toBe(MkMediaKind::Image)
        ->and($media->collection)->toBe('gallery')
        ->and($media->mime_type)->toStartWith('image/')
        ->and($media->size)->toBeGreaterThan(0)
        // El archivo EXISTE en el disk, no sólo la fila.
        ->and(Storage::disk($media->disk)->exists($media->path))->toBeTrue();
});

test('sin disk explícito guarda en el disk del rol público, no en el default de la app', function () {
    // 🔴 El default de la app en RETO es `local` (privado, sin URL): una foto
    // de galería guardada ahí tenía link a `/storage/…` y el archivo en otro
    // lado. Por eso cada servicio de RETO pasaba `'public'` a mano.
    config()->set('filesystems.disks.media_public', [
        'driver' => 'local',
        'root' => sys_get_temp_dir().'/mk-director-tests-public-'.getmypid(),
    ]);
    config()->set('mk_director.storage.public_disk', 'media_public');
    $owner = UploadOwner::create([]);

    $media = $owner->attachUploadedFile(UploadedFile::fake()->image('foto.jpg'), 'gallery');

    expect($media->disk)->toBe('media_public')
        ->and(Storage::disk('media_public')->exists($media->path))->toBeTrue()
        ->and(Storage::disk('local')->exists($media->path))->toBeFalse();

    Storage::disk('media_public')->deleteDirectory('gallery');
});

test('mide ancho y alto de la imagen', function () {
    // Las dimensiones se leen del TEMPORAL antes de guardar: releer lo guardado
    // de un disk remoto (R2, S3) sería bajar entero el archivo recién subido.
    $owner = UploadOwner::create([]);

    $media = $owner->attachUploadedFile(UploadedFile::fake()->image('foto.jpg', 320, 240));

    expect($media->width)->toBe(320)
        ->and($media->height)->toBe(240);
});

test('deduce kind Video y deja duration en null', function () {
    // `duration` en null es HONESTO: leerla exige ffprobe y el paquete no va a
    // arrastrar esa dependencia. Un cero fingido sería peor.
    $owner = UploadOwner::create([]);

    $media = $owner->attachUploadedFile(
        UploadedFile::fake()->create('clip.mp4', 128, 'video/mp4')
    );

    expect($media->kind)->toBe(MkMediaKind::Video)
        ->and($media->duration)->toBeNull()
        ->and($media->width)->toBeNull();
});

test('guarda un PDF como kind Document, con su archivo en el disk', function () {
    // RETO necesita planos y documentos legales. Un PDF tiene archivo propio
    // igual que una imagen, pero no tiene dimensiones ni duración: esas
    // columnas quedan en null, no en un cero inventado.
    $owner = UploadOwner::create([]);

    $media = $owner->attachUploadedFile(
        UploadedFile::fake()->create('plano.pdf', 300, 'application/pdf'),
        'gallery',
        'local',
    );

    expect($media->kind)->toBe(MkMediaKind::Document)
        ->and($media->kind->hasStoredFile())->toBeTrue()
        ->and($media->mime_type)->toBe('application/pdf')
        ->and($media->size)->toBe(300 * 1024)
        ->and($media->disk)->toBe('local')
        ->and($media->path)->toStartWith('gallery/')
        ->and($media->width)->toBeNull()
        ->and($media->height)->toBeNull()
        ->and($media->duration)->toBeNull()
        // El archivo EXISTE en el disk, no sólo la fila.
        ->and(Storage::disk('local')->exists($media->path))->toBeTrue();
});

test('RECHAZA cualquier otro archivo que no sea imagen, video o PDF', function (string $nombre, string $mime) {
    // De documentos, SÓLO PDF. Aceptar texto, zip u Office crearía filas que
    // ninguna UI sabe mostrar, y cada formato es una superficie de entrada más.
    $owner = UploadOwner::create([]);

    expect(fn () => $owner->attachUploadedFile(
        UploadedFile::fake()->create($nombre, 10, $mime)
    ))->toThrow(InvalidArgumentException::class, $mime);

    expect(MkMedia::count())->toBe(0);
})->with([
    'texto plano' => ['notas.txt', 'text/plain'],
    'zip' => ['todo.zip', 'application/zip'],
    'word' => ['contrato.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
]);

test('el kind sale del CONTENIDO, no de la extensión', function () {
    // 🔴 EL TEST QUE JUSTIFICA USAR getMimeType(). Un archivo de video con
    // nombre `.jpg` NO es una imagen. Si el kind saliera de la extensión,
    // entraría como Image y después no se podría mostrar — y la validación de
    // tamaño que el consumer aplicó "a las imágenes" habría sido la equivocada.
    $owner = UploadOwner::create([]);

    $media = $owner->attachUploadedFile(
        UploadedFile::fake()->create('disfrazado.jpg', 64, 'video/mp4')
    );

    expect($media->kind)->toBe(MkMediaKind::Video);
});

test('respeta las posiciones y las autoincrementa por colección', function () {
    $owner = UploadOwner::create([]);

    $a = $owner->attachUploadedFile(UploadedFile::fake()->image('a.jpg'), 'gallery');
    $b = $owner->attachUploadedFile(UploadedFile::fake()->image('b.jpg'), 'gallery');
    $otra = $owner->attachUploadedFile(UploadedFile::fake()->image('c.jpg'), 'cover');

    expect($a->position)->toBe(1)
        ->and($b->position)->toBe(2)
        // Otra colección arranca su propia numeración.
        ->and($otra->position)->toBe(1);
});

/**
 * A crafted multipart request can make Symfony build an `UploadedFile` that
 * points at any file of the server (CVE-2026-149603). A request without the
 * `file` rule on that field would copy it to the public disk.
 */
test('rejects a file that PHP did not upload: nothing stored, no row', function () {
    $owner = UploadOwner::create([]);
    $serverFile = tempnam(sys_get_temp_dir(), 'mk');
    file_put_contents($serverFile, UploadedFile::fake()->image('a.jpg')->getContent());

    try {
        expect(fn () => $owner->attachUploadedFile(new UploadedFile($serverFile, 'a.jpg', 'image/jpeg', UPLOAD_ERR_OK, false), 'gallery'))
            ->toThrow(InvalidArgumentException::class, 'El archivo no se subió correctamente.');
    } finally {
        unlink($serverFile);
    }

    expect(MkMedia::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('gallery'))->toBe([]);
});
