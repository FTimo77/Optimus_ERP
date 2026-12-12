<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ErpAlertaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly string $categoria;

    public readonly string $prioridad;

    public readonly string $titulo;

    public readonly string $mensaje;

    public readonly string $urlAccion;

    public readonly ?string $referenciaPlaca;

    public readonly string $actorNombre;

    /**
     * @param  array{
     *     categoria?: string,
     *     prioridad?: string,
     *     titulo: string,
     *     mensaje: string,
     *     url_accion?: string,
     *     referencia_placa?: ?string,
     *     actor_nombre?: ?string
     * }  $datos
     */
    public function __construct(array $datos)
    {
        $this->categoria = (string) ($datos['categoria'] ?? 'validacion_documental');
        $prioridad = strtolower(trim((string) ($datos['prioridad'] ?? 'media')));
        $this->prioridad = in_array($prioridad, ['alta', 'media', 'baja'], true) ? $prioridad : 'media';
        $this->titulo = trim((string) ($datos['titulo'] ?? 'Nueva notificación'));
        $this->mensaje = trim((string) ($datos['mensaje'] ?? ''));
        $this->urlAccion = (string) ($datos['url_accion'] ?? '/dashboard');
        $placa = isset($datos['referencia_placa']) && trim((string) $datos['referencia_placa']) !== ''
            ? strtoupper(trim((string) $datos['referencia_placa']))
            : null;
        $this->referenciaPlaca = $placa;
        $this->actorNombre = trim((string) ($datos['actor_nombre'] ?? 'Sistema'));
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $canalesConfig = config('notificaciones_erp.canales_activos', ['database']);
        if (! is_array($canalesConfig) || $canalesConfig === []) {
            $canalesConfig = ['database'];
        }

        $canales = [];
        if (in_array('database', $canalesConfig, true)) {
            $canales[] = 'database';
        }

        $metaCategoria = $this->metaCategoria();
        $permiteCorreo = (bool) ($metaCategoria['enviar_correo'] ?? true);
        $usuarioAceptaCorreo = (bool) ($notifiable->recibir_notificaciones_correo ?? true);
        $tieneEmail = is_string($notifiable->email ?? null) && trim($notifiable->email) !== '';

        if (in_array('mail', $canalesConfig, true) && $permiteCorreo && $usuarioAceptaCorreo && $tieneEmail) {
            $canales[] = 'mail';
        }

        return $canales !== [] ? $canales : ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $meta = $this->metaCategoria();

        return [
            'categoria' => $this->categoria,
            'categoria_etiqueta' => (string) ($meta['etiqueta'] ?? ucfirst(str_replace('_', ' ', $this->categoria))),
            'icono' => (string) ($meta['icono'] ?? '🔔'),
            'prioridad' => $this->prioridad,
            'titulo' => $this->titulo,
            'mensaje' => $this->mensaje,
            'url_accion' => $this->urlAccion,
            'referencia_placa' => $this->referenciaPlaca,
            'actor_nombre' => $this->actorNombre,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $meta = $this->metaCategoria();
        $prefijo = (string) ($meta['asunto_prefijo'] ?? '[Optimus ERP]');
        $etiquetaPrioridad = match ($this->prioridad) {
            'alta' => 'Prioridad ALTA',
            'baja' => 'Prioridad Baja',
            default => 'Prioridad Media',
        };

        $mail = (new MailMessage)
            ->subject(trim("{$prefijo} {$this->titulo}"))
            ->greeting('Hola '.($notifiable->name ?? 'usuario').',')
            ->line("{$this->titulo} ({$etiquetaPrioridad})")
            ->line($this->mensaje);

        if ($this->referenciaPlaca !== null) {
            $mail->line("Vehículo de referencia: {$this->referenciaPlaca}");
        }

        return $mail
            ->action('Abrir en Optimus ERP', url($this->urlAccion))
            ->line("Originado por: {$this->actorNombre}")
            ->salutation('Saludos, Optimus ERP');
    }

    /**
     * @return array<string, mixed>
     */
    private function metaCategoria(): array
    {
        $categorias = config('notificaciones_erp.categorias', []);

        return is_array($categorias[$this->categoria] ?? null)
            ? $categorias[$this->categoria]
            : [];
    }
}
