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
                && !str_contains($m->ticket, 'Supervisor')    // firmas apagadas
                && !str_contains($m->ticket, 'POR COMPRAR')   // apagado en el correo
                && !str_contains($m->ticket, "\x1B")           // sin comandos de impresora
                // En el correo, lo que queda para el siguiente turno va en negrita
                && str_contains($m->render(), '<strong>Queda para el sig. turno');
        });
    }

    public function test_apagado_no_envia(): void
    {
        $this->actuarComo('mesero');
        $this->putJson('/api/configuracion/correo-cierre', ['correos' => ['dueno@ejemplo.com']])->assertOk();

        $this->abrirYCerrar();

        Mail::assertNothingSent();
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
