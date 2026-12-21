<!DOCTYPE html>
<html lang="es">
<head><meta charset="utf-8"><title>Cierre de caja</title></head>
<body style="margin:0;padding:24px;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#111827;">
    <div style="max-width:520px;margin:0 auto;">
        <p style="margin:0 0 12px;font-size:14px;color:#4b5563;">
            {{ $negocio }} · cierre del turno #{{ $turno->id }} de {{ $turno->caja?->nombre }}.
        </p>
        <pre style="margin:0;padding:20px;background:#ffffff;border:1px solid #e5e7eb;border-radius:8px;font-family:'Courier New',Consolas,monospace;font-size:13px;line-height:1.4;white-space:pre;overflow-x:auto;">{!! $ticketHtml !!}</pre>
        <p style="margin:12px 0 0;font-size:12px;color:#9ca3af;">Enviado automáticamente al cerrar el turno.</p>
    </div>
</body>
</html>
