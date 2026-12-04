<?php

declare(strict_types=1);

namespace Mk\Director\Help;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Archivo Markdown con front matter → {@see MkHelpDocument}.
 *
 *   ---
 *   title: Aprobar una verificación
 *   audience: admin          # una de `mk_director.help.audiences`; IGUAL a la carpeta de arriba
 *   order: 20                # entre sus hermanos; default 0
 *   ability: admin.kyc.approve   # opcional e INFORMATIVO: nunca esconde el artículo
 *   screens: [admin.kyc.index]
 *   related: [admin/retiros/pagar]
 *   sources: [api:app/Modules/Kyc/**, admin:modules/kyc/**]   # opcional; lo lee `mk:help:stale`
 *   ---
 *
 * El slug es la ruta relativa sin `.md`; un `index.md` toma el de su carpeta
 * (`admin/kyc/index.md` → `admin/kyc`). El padre es la carpeta que lo contiene.
 *
 * Las imágenes (`![Menú KYC](img/kyc-menu.webp)`) son archivos del manual, con
 * la ruta RELATIVA A LA CARPETA DEL `.md`, como las resuelve cualquier editor de
 * Markdown: `admin/kyc/aprobar.md` → `admin/kyc/img/kyc-menu.webp`. Sólo
 * png/jpg/jpeg/webp, dentro de la carpeta de los manuales. Una URL externa, un
 * archivo que falta o que no es una imagen hacen fallar la sync.
 *
 * Un enlace a otro artículo se escribe con su SLUG, igual que en `related`:
 * `[Pagar un retiro](admin/retiros/pagar)`, con `#ancla` opcional. Todo enlace
 * sin esquema (`https:`, `mailto:`, `tel:`) se lee así, y uno que no lleva a un
 * artículo hace fallar la sync: `../pagar`, `/manual/x` o un slug mal escrito.
 * El front lo convierte en la URL de su manual (`manualHref(slug)`).
 */
final class MkHelpParser
{
    /** The audiences when the app does not set `mk_director.help.audiences`. */
    public const AUDIENCES = ['admin', 'member', 'business'];

    public const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    /**
     * `![alt](ruta)` y `![alt](ruta "título")`; el grupo 1 es la ruta. Las
     * imágenes por referencia (`![alt][ref]`) no se reconocen.
     */
    public const IMAGE_PATTERN = '/!\[[^\]]*\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/';

    /**
     * `[texto](href)` sin el `!` de una imagen; el grupo 1 es el href. Los
     * enlaces por referencia (`[texto][ref]`) no se reconocen.
     */
    private const LINK_PATTERN = '/(?<!!)\[[^\]]*\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/';

    /**
     * @param  list<string>|null  $repos  los alias que acepta `sources`; null =
     *                                    las claves de `mk_director.help.repos`
     * @param  list<string>|null  $audiences  las carpetas de arriba que acepta; null =
     *                                        `mk_director.help.audiences`, o {@see AUDIENCES} sin esa clave
     */
    public function __construct(private readonly ?array $repos = null, private readonly ?array $audiences = null) {}

    /** @return list<string> */
    private function audiences(): array
    {
        if ($this->audiences !== null) {
            return $this->audiences;
        }

        // Without a booted app (a bare unit test) there is no config to read.
        return array_values((array) (app()->bound('config') ? config('mk_director.help.audiences', self::AUDIENCES) : self::AUDIENCES));
    }

    /**
     * Los enlaces del cuerpo a otro artículo: cada href sin esquema, tal como
     * está escrito → su slug (sin `#ancla` ni `?consulta`). Que existan lo
     * decide la sync.
     *
     * @return array<string, string>
     */
    public static function articleLinks(string $body): array
    {
        preg_match_all(self::LINK_PATTERN, $body, $matches);

        $slugs = [];
        foreach ($matches[1] as $href) {
            if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href) !== 1) {
                $slugs[$href] = (string) preg_replace('/[#?].*$/s', '', $href);
            }
        }

        return $slugs;
    }

    /** @throws MkHelpContentException */
    public function parse(string $root, string $file): MkHelpDocument
    {
        $root = rtrim(str_replace('\\', '/', $root), '/').'/';
        $path = str_replace('\\', '/', $file);

        if (! str_starts_with($path, $root) || ! str_ends_with($path, '.md')) {
            throw new MkHelpContentException("{$file}: no es un .md dentro de {$root}");
        }

        $relative = substr($path, strlen($root), -3);
        $slug = basename($relative) === 'index' ? dirname($relative) : $relative;
        $rel = $relative.'.md';

        if ($slug === '.' || ! str_contains($relative, '/')) {
            throw new MkHelpContentException("{$rel}: tiene que estar dentro de una carpeta de audiencia (".implode(', ', $this->audiences()).')');
        }

        $raw = file_get_contents($file);

        if ($raw === false) {
            throw new MkHelpContentException("{$rel}: no se pudo leer");
        }

        [$front, $body] = $this->split($raw, $rel);

        $folder = explode('/', $slug)[0];
        $audience = $front['audience'] ?? null;

        if (! in_array($audience, $this->audiences(), true)) {
            throw new MkHelpContentException("{$rel}: `audience` tiene que ser una de ".implode(', ', $this->audiences()));
        }

        if ($audience !== $folder) {
            throw new MkHelpContentException("{$rel}: `audience: {$audience}` no coincide con su carpeta `{$folder}/`");
        }

        $title = $front['title'] ?? null;

        if (! is_string($title) || trim($title) === '') {
            throw new MkHelpContentException("{$rel}: falta `title`");
        }

        $order = $front['order'] ?? 0;

        if (! is_int($order)) {
            throw new MkHelpContentException("{$rel}: `order` tiene que ser un número entero");
        }

        $ability = $front['ability'] ?? null;

        if ($ability !== null && (! is_string($ability) || $ability === '')) {
            throw new MkHelpContentException("{$rel}: `ability` tiene que ser texto");
        }

        return new MkHelpDocument(
            slug: $slug,
            audience: $audience,
            title: trim($title),
            order: $order,
            ability: $ability,
            screens: $this->stringList($front, 'screens', $rel),
            related: $this->stringList($front, 'related', $rel),
            sources: $this->sources($front, $rel),
            body: $body,
            imagePaths: $this->images($root, dirname($path), $body, $rel),
            parentSlug: str_contains($slug, '/') ? dirname($slug) : null,
            hash: hash('sha256', $raw),
        );
    }

    /**
     * Las imágenes del cuerpo: la ruta tal como está escrita → el archivo.
     *
     * @return array<string, string>
     */
    private function images(string $root, string $folder, string $body, string $rel): array
    {
        preg_match_all(self::IMAGE_PATTERN, $body, $matches);
        $realRoot = realpath($root);
        $images = [];

        foreach (array_unique($matches[1]) as $ref) {
            if (preg_match('#^([a-z][a-z0-9+.-]*:|/)#i', $ref) === 1) {
                throw new MkHelpContentException("{$rel}: la imagen `{$ref}` tiene que ser un archivo del manual, con la ruta relativa al .md");
            }

            $file = realpath($folder.'/'.rawurldecode($ref));

            if ($file === false || ! is_file($file)) {
                throw new MkHelpContentException("{$rel}: no existe la imagen `{$ref}`");
            }

            if ($realRoot === false || ! str_starts_with($file, $realRoot.DIRECTORY_SEPARATOR)) {
                throw new MkHelpContentException("{$rel}: la imagen `{$ref}` está fuera de la carpeta de los manuales");
            }

            if (! in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true) || @getimagesize($file) === false) {
                throw new MkHelpContentException("{$rel}: `{$ref}` no es una imagen ".implode('/', self::IMAGE_EXTENSIONS));
            }

            $images[$ref] = $file;
        }

        return $images;
    }

    /** @return array{0: array<string, mixed>, 1: string} el front matter y el cuerpo */
    private function split(string $raw, string $rel): array
    {
        $text = str_starts_with($raw, "\u{FEFF}") ? substr($raw, 3) : $raw;

        if (preg_match('/\A---\R(.*?)\R---[ \t]*(?:\R|\z)(.*)\z/s', $text, $m) !== 1) {
            throw new MkHelpContentException("{$rel}: falta el front matter (`---` arriba y abajo)");
        }

        try {
            $front = Yaml::parse($m[1]);
        } catch (ParseException $e) {
            throw new MkHelpContentException("{$rel}: front matter inválido: {$e->getMessage()}");
        }

        if (! is_array($front)) {
            throw new MkHelpContentException("{$rel}: el front matter tiene que ser una lista de claves");
        }

        return [$front, trim($m[2])."\n"];
    }

    /**
     * `sources`: `<repo>:<ruta o glob>` del código que describe el artículo, con
     * `<repo>` un alias de `mk_director.help.repos`. Sólo lo usa `mk:help:stale`.
     *
     * @param  array<string, mixed>  $front
     * @return list<string>
     */
    private function sources(array $front, string $rel): array
    {
        $sources = $this->stringList($front, 'sources', $rel);

        if ($sources === []) {
            return [];
        }

        $repos = $this->repos ?? array_keys((array) config('mk_director.help.repos', []));

        foreach ($sources as $source) {
            [$repo, $path] = array_pad(explode(':', $source, 2), 2, '');

            if (trim($path) === '') {
                throw new MkHelpContentException("{$rel}: `sources` se escribe `<repo>:<ruta>`, no `{$source}`");
            }

            if (! in_array($repo, $repos, true)) {
                throw new MkHelpContentException("{$rel}: `sources` usa el repo `{$repo}`, que no está en `mk_director.help.repos` (".implode(', ', $repos).')');
            }
        }

        return $sources;
    }

    /**
     * @param  array<string, mixed>  $front
     * @return list<string>
     */
    private function stringList(array $front, string $key, string $rel): array
    {
        $value = $front[$key] ?? [];

        if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn ($v) => ! is_string($v) || $v === '') !== []) {
            throw new MkHelpContentException("{$rel}: `{$key}` tiene que ser una lista de textos");
        }

        return $value;
    }
}
