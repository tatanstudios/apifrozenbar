<?php

namespace Tests\Feature;

use App\Mail\CierreTurnoMail;
use App\Models\Caja;
use App\Models\ConfiguracionNegocio;
use App\Models\TurnoCaja;
use Database\Seeders\CajaSeeder;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CorreoCierreTest extends TestCase
{
    private Caja $caja;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CajaSeeder::class);
        $this->caja = Caja::first();
        Mail::fake();
    }

    private function abrirYCerrar(float $fondo = 50, float $contado = 50): TurnoCaja
    {
        $this->fondoDeCaja($fondo);
        $this->postJson('/api/caja/turnos/abrir', ['caja_id' => $this->caja->id])->assertCreated();
        $turno = TurnoCaja::where('caja_id', $this->caja->id)->latest('id')->first();
        $this->postJson("/api/caja/turnos/{$turno->id}/cerrar", ['efectivo_contado' => $contado])->assertOk();

        return $turno->fresh();
    }

    public function test_el_mesero_configura_correos_y_secciones(): void
    {
        $this->actuarComo('mesero');

        $this->putJson('/api/configuracion/correo-cierre', [
            'correos'   => ['Dueno@Ejemplo.com', 'socio@ejemplo.com', 'dueno@ejemplo.com'],
            'secciones' => ['productos' => false, 'firmas' => false],
        ])->assertOk()
            ->assertJsonPath('correos', ['dueno@ejemplo.com', 'socio@ejemplo.com'])
            ->assertJsonPath('data.productos', false)
            ->assertJsonPath('data.total_vendido', true);

        // Las secciones del correo no cambian las del ticket impreso
        $this->assertTrue(ConfiguracionNegocio::actual()->seccionesCierre()['productos']);

        $this->putJson('/api/configuracion/correo-cierre', ['correos' => ['no-es-correo']])->assertStatus(422);
    }

    public function test_sin_el_permiso_no_se_configura(): void
    {
        $this->actuarComo('encargado_inventario');
        $this->getJson('/api/configuracion/correo-cierre')->assertForbidden();
    }

    public function test_no_se_enciende_sin_correos(): void
    {
        $this->actuarComo('mesero');
        $this->putJson('/api/configuracion/correo-cierre', ['activo' => true])
            ->assertStatus(422)->assertJsonPath('message', 'Agrega al menos un correo en Ajustes antes de encender el envío');
        $this->assertFalse(ConfiguracionNegocio::actual()->correo_cierre_activo);
    }

    public function test_al_cerrar_el_turno_se_envia_el_cierre_con_sus_secciones(): void
    {
        $this->actuarComo('mesero');
        $this->putJson('/api/configuracion/correo-cierre', [
            'correos' => ['dueno@ejemplo.com', 'socio@ejemplo.com'], 'secciones' => ['firmas' => false, 'por_comprar' => false],
        ])->assertOk();
        $this->putJson('/api/configuracion/correo-cierre', ['activo' => true])
            ->assertOk()->assertJsonPath('message', 'Envío del cierre por correo encendido');

        $turno = $this->abrirYCerrar(50, 48);

        Mail::assertSent(CierreTurnoMail::class, function (CierreTurnoMail $m) use ($turno) {
            return $m->hasTo('dueno@ejemplo.com') && $m->hasTo('socio@ejemplo.com') && $m->turno->id === $turno->id
                && str_contains($m->ticket, 'CIERRE DE CAJA')
                && str_contains($m->ticket, 'FALTANTE')
                // Sin número de turno ni quién abrió o cerró
                && !str_contains(strtolower($m->ticket . $m->render() . $m->envelope()->subject), 'turno #')
                && !str_contains($m->ticket, 'Abrió') && !str_contains($m->ticket, 'Cerró')
                && !str_contains($m->ticket, 'Supervisor')    // firmas apagadas
                && !str_contains($m->ticket, 'POR COMPRAR')   // apagado en el correo
                && !str_contains($m->ticket, "\x1B")           // sin comandos de impresora
                // En el correo, lo que queda para el siguiente turno va en negrita
                && str_contains($m->render(), '<strong>Queda para el sig. turno')
                && str_contains($m->render(), '<strong>VENTA DEL TURNO')
                // La fecha va completa debajo de su título (en el teléfono se partía)
                && str_contains($m->render(), 'Apertura<br><span style="white-space:nowrap;">' . $turno->abierto_at->format('d-m-Y H:i'))
                && str_contains($m->render(), 'Cierre<br><span style="white-space:nowrap;">' . $turno->cerrado_at->format('d-m-Y H:i'))
                && !str_contains($m->ticket, 'Fondo del turno');
        });
    }

    public function test_apagado_no_envia(): void
    {
        $this->actuarComo('mesero');
        $this->putJson('/api/configuracion/correo-cierre', ['correos' => ['dueno@ejemplo.com']])->assertOk();

        $this->abrirYCerrar();

        Mail::assertNothingSent();
    }

    public function test_el_mesero_reenvia_un_cierre_del_historial(): void
    {
        $this->actuarComo('mesero');
        $turno = $this->abrirYCerrar();
        $this->abrirYCerrar(); // hay uno más reciente: se reenvía el elegido

        // Sin correos configurados lo dice
        $this->postJson("/api/caja/turnos/{$turno->id}/correo")->assertStatus(422)
            ->assertJsonPath('message', 'No hay correos configurados para el cierre');

        // Con el envío automático apagado también se puede reenviar
        $this->putJson('/api/configuracion/correo-cierre', ['correos' => ['dueno@ejemplo.com']])->assertOk();
        $this->getJson('/api/caja/turnos')->assertOk()->assertJsonPath('total', 2);
        $this->postJson("/api/caja/turnos/{$turno->id}/correo")->assertOk()
            ->assertJsonPath('message', "Cierre del turno #{$turno->id} enviado a dueno@ejemplo.com");
        Mail::assertSent(CierreTurnoMail::class, fn (CierreTurnoMail $m) => $m->turno->id === $turno->id);

        // Un turno abierto no se envía
        $abierto = $this->postJson('/api/caja/turnos/abrir', ['caja_id' => $this->caja->id])->json('turno.id');
        $this->postJson("/api/caja/turnos/{$abierto}/correo")->assertStatus(422);
        Mail::assertSent(CierreTurnoMail::class, 1);

        $this->actuarComo('editor');
        $this->postJson("/api/caja/turnos/{$turno->id}/correo")->assertForbidden();
    }

    public function test_prueba_manda_el_ultimo_cierre(): void
    {
        $this->actuarComo('mesero');
        $this->postJson('/api/configuracion/correo-cierre/prueba')->assertStatus(422);

        $this->putJson('/api/configuracion/correo-cierre', ['correos' => ['dueno@ejemplo.com']])->assertOk();
        $turno = $this->abrirYCerrar();
        $this->postJson('/api/configuracion/correo-cierre/prueba')->assertOk()
            ->assertJsonPath('message', "Se envió el último cierre (turno #{$turno->id}) a dueno@ejemplo.com");

        Mail::assertSent(CierreTurnoMail::class, 1);
    }
}
