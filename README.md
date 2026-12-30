# Imagina Player

Reproductor de audio, video, listas, podcast y radio en vivo para WordPress. Un
solo reproductor, con la marca del sitio, para todo lo que suena o se ve en él.

![Un episodio con su forma de onda y sus capítulos](docs/preview.png)

Versión actual: **1.67.1**. Necesita WordPress 6.5 y PHP 8.0, o más nuevos;
probado hasta WordPress 7.2. La lista completa de funciones, las preguntas
frecuentes y los cambios de cada versión están en [`readme.txt`](readme.txt),
que es el documento que manda.

## Qué hace

- **Audio con forma de onda.** Ocho apariencias, desde una onda a todo el ancho
  hasta un solo botón. La onda se calcula una vez, en el servidor con ffmpeg o en
  el navegador de quien entra, y queda guardada.
- **Video.** Del propio sitio (MP4, HLS), de YouTube o de Vimeo, con los mismos
  controles y tres apariencias. Con una portada propia, no se pide nada a YouTube
  ni a Vimeo hasta darle play; sin ella, se baja su imagen.
- **Listas.** A mano, con las entradas del sitio, con el feed de un podcast o con
  un canal de YouTube.
- **Radio en vivo.** Icecast y SHOUTcast: canción que suena, reconexión,
  dirección de respaldo y ventana aparte.
- **Contenido para clientes.** Reglas por sesión, rol, compra o membresía, muestra
  gratis cortada en el servidor y lecciones que se completan al verlas (Tutor LMS,
  LifterLMS, Sensei LMS y LearnDash).
- **Archivos protegidos.** Enlaces firmados que vencen. No es DRM.
- **Capas sobre el video.** Botones, formularios y captura de correos, con envío a
  Mailchimp, Brevo, MailerLite, FluentCRM o un webhook.
- **Transcripción, capítulos y subtítulos**, y datos estructurados de video.
- **Estadísticas** en el propio sitio, sin cookies.
- **Paso desde Radio Player y HTML5 Audio Player** sin tocar las páginas.

El código solo se carga en las páginas que tienen un reproductor: con un audio son
10,3 kB de JavaScript y 14,2 kB de CSS, comprimidos con gzip.

## Uso

**Bloques:** _Imagina Reproductor de Audio_, _Imagina Reproductor de Vídeo_ e
_Imagina Lista de reproducción_, en la categoría Multimedia.

**Elementor** (3.5 o más nuevo): los mismos tres, en la categoría Imagina Player.

**Shortcodes:**

```
[imagina_player src="https://example.com/episodio.mp3" title="Antes de abrir la puerta" artist="Tinto y Mostrador"]
[imagina_player src="https://radio.example.com/live" title="Radio Cámbulo" station="yes" popup="yes"]
[imagina_playlist category="podcast" number="10"]
[imagina_time at="1:35"]La segunda pregunta[/imagina_time]
```

Los diseños, la protección, las estadísticas, los correos y las integraciones
están en el menú **Imagina Player** del escritorio.

## Instalación

Descarga el ZIP de la rama
[`release`](https://github.com/augusto97/imagina-player/tree/release) y súbelo en
la pantalla de plugins. Desde la 1.59.0, el sitio avisa cuando hay una versión
nueva y se actualiza como cualquier otro plugin (`src/Support/Updates.php`).

## Desarrollo

```sh
npm ci
npm run build          # o `npm start` para recompilar al guardar
npm test               # estilo, tipos y las pruebas; no necesita WordPress
./bin/build-zip.sh     # genera dist/imagina-player-<versión>.zip
```

La carpeta `build/` está versionada a propósito: al clonar el repositorio dentro
de `wp-content/plugins/` el plugin funciona sin compilar nada.

| Carpeta | Qué hay |
|---|---|
| `src/` | PHP, espacio de nombres `ImaginaPlayer\` |
| `assets/src/` | TypeScript y estilos: sitio, editor, panel y Elementor |
| `blocks/` | Los tres bloques |
| `build/` | Lo compilado |
| `languages/` | Plantilla y dos españoles: el de España (`es_ES`) y el de América (`es_419`) |
| `tests/` | Pruebas |

### Publicar una versión

1. Sube el número en `imagina-player.php` (la cabecera y la constante `VERSION`),
   en `package.json`, en los `block.json` y en el `Stable tag` de `readme.txt`, y
   añade la entrada al historial. `tests/test-release.php` falla si no coinciden.
2. `npm run build`, `npm test` y `./bin/build-zip.sh`.
3. Pon el ZIP en la rama `release` y genera `update.json` con
   `php bin/make-update.php <commit>`, con el commit que contiene el ZIP. Ese
   archivo es el que leen los sitios para saber que hay una versión nueva.

### Traducciones

No hace falta `gettext`: las tres herramientas están en `bin/`.

```sh
php bin/make-pot.php                                     # extrae las cadenas del código
php bin/merge-po.php languages/imagina-player-es_ES.po   # trae las nuevas al .po
#   … rellena los msgstr vacíos …
php bin/make-es-419.php                                  # saca de él el español de América
php bin/make-mo.php languages/imagina-player-es_ES.po    # compila el .mo y los .json
php bin/make-mo.php languages/imagina-player-es_419.po
```

Para un idioma nuevo, copia `languages/imagina-player.pot` a
`languages/imagina-player-<locale>.po`, ajusta `Language:` y `Plural-Forms:` en
la cabecera, traduce y compílalo igual.

`es_419` no se edita a mano: sale de `es_ES` cambiando las palabras de la lista de
`bin/make-es-419.php`. Lo reciben todos los países de habla hispana menos España
(`src/Support/Translations.php`).

## Documentación

- [`readme.txt`](readme.txt): funciones, preguntas frecuentes e historial. Al día.
- [Medios protegidos](docs/PROTECCION.md): enlaces firmados, nginx y caché.
- [Análisis](docs/ANALISIS.md), [arquitectura](docs/ARQUITECTURA.md) y
  [plan de video](docs/VIDEO-ROADMAP.md): son de las primeras versiones. Sirven
  para saber por qué se hizo así, no para saber qué hace hoy.

## Licencia

GPL-2.0-or-later.
