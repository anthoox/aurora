# Assets de Filament y calendario

Aurora versiona los assets publicados que necesita para ejecutar Filament y Guava sin depender de un CDN durante el despliegue.

Tras actualizar paquetes Composer (Filament, Livewire o Guava), ejecutar desde la raíz:

```bash
php artisan optimize:clear
php artisan filament:assets
```

El comando publica los assets oficiales desde `vendor/` en `public/js/filament`, `public/css/filament`, `public/fonts/filament` y los componentes Alpine de Guava. También publica el build oficial de EventCalendar 4.5.0 en `public/js/guava/calendar/calendar-script.js` y `public/vendor/event-calendar/4.5.0/event-calendar.min.css` mediante el registro de `AppServiceProvider`.

Estos archivos publicados deben incluirse en el artefacto de despliegue (y versionarse si el proyecto no los genera durante CI). No se versionan credenciales, `.env`, copias de seguridad ni `package-lock.json` por este proceso.
