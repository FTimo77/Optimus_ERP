<?php

namespace Database\Seeders;

use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Limpiar caché de permisos de Spatie
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // ==========================================
        // 2. CREACIÓN DE PERMISOS POR DEPARTAMENTO
        // ==========================================
        $permisos = [
            // Comercial / Inventario
            'ver inventario',
            'ver inventario vehiculos',
            'ver historico vehiculos',
            'cambiar ubicacion patio',
            'gestionar entrega recepcion patio',
            'gestionar clientes',
            'vender vehiculo',
            'reservar vehiculo',
            'generar cotizaciones',

            // Administración / Compras / Finanzas
            'aprobar o rechazar solicitudes de compra',
            'editar costo adquisicion',
            'ver reportes financieros',
            'ver multas',
            'ver precio de adquisicion',
            'ver pagos y comprobantes',
            'ver costos vehiculos',
            'gestionar costos vehiculos',

            // Conductor / Logística de Retiro y Recepción Física
            'ver conductor',
            'gestionar traslados conductor',
            'registrar recepcion conductor',

            // Alistamiento / Preparación de Vehículos
            'ver alistamiento',
            'gestionar alistamiento',
            'aprobar alistamiento',

            // Compras / Repuestos y Faltantes
            'ver compras',
            'gestionar compras',

            // Bodega / Inventario de Herramientas y Accesorios por Vehículo
            'ver bodega',
            'recibir herramientas bodega',
            'gestionar inventario bodega',
        ];

        foreach ($permisos as $permiso) {
            Permission::firstOrCreate(['name' => $permiso]);
        }

        // ==========================================
        // 3. CREACIÓN DE ROLES Y ASIGNACIÓN
        // ==========================================

        // 1. Administrador / Gerencia (Acceso Total)
        $admin = Role::firstOrCreate(['name' => 'Administrador']);
        $admin->syncPermissions(Permission::all());

        // 2. Compras (Negocia y registra la compra de autos y repuestos)
        $compras = Role::firstOrCreate(['name' => 'Compras']);
        $compras->syncPermissions([
            'ver inventario',
            'editar costo adquisicion',
            'ver precio de adquisicion',
            'ver compras',
            'gestionar compras',
        ]);

        // 3. Administración (Verifica papeles tras compra aprobada, custodia carpeta física y matrículas; sin acceso a Mis Ventas)
        $permisosAdministracion = [
            'ver inventario',
            'aprobar o rechazar solicitudes de compra',
            'editar costo adquisicion',
            'ver reportes financieros',
            'ver multas',
            'ver precio de adquisicion',
            'ver pagos y comprobantes',
            'ver costos vehiculos',
            'gestionar costos vehiculos',
        ];
        $administracion = Role::firstOrCreate(['name' => 'Administracion']);
        $administracion->syncPermissions($permisosAdministracion);

        // Si existen alias legados (Administrativo / Administración), asegurar que tampoco tengan permisos de Mis Ventas
        Role::query()
            ->whereIn('name', ['Administrativo', 'Administración'])
            ->get()
            ->each(static function (Role $rolLegado) use ($permisosAdministracion): void {
                $rolLegado->syncPermissions($permisosAdministracion);
            });

        // 3.5 Conductor (Recoge vehículos, levanta fotos/checklist inicial, alerta a Compras y entrega a Alistamiento)
        $conductor = Role::firstOrCreate(['name' => 'Conductor']);
        $conductor->syncPermissions([
            'ver conductor',
            'gestionar traslados conductor',
            'registrar recepcion conductor',
        ]);

        // 4. Alistamiento y Jefe de Alistamiento (Recibe el auto tras entrega del Conductor / validación, lo prepara y lo envía a Inventario)
        $rolAlistamiento = Role::firstOrCreate(['name' => 'Alistamiento']);
        $rolAlistamiento->syncPermissions([
            'ver inventario',
            'ver alistamiento',
            'gestionar alistamiento',
            'aprobar alistamiento',
        ]);

        $alistamiento = Role::firstOrCreate(['name' => 'Jefe de Alistamiento']);
        $alistamiento->syncPermissions([
            'ver inventario',
            'ver alistamiento',
            'gestionar alistamiento',
            'aprobar alistamiento',
        ]);

        // Estados operativos base requeridos por el flujo Conductor -> Alistamiento -> Inventario
        EstadoVehiculo::firstOrCreate(['nombre' => 'Pendiente de Retiro']);
        EstadoVehiculo::firstOrCreate(['nombre' => 'En Traslado Conductor']);
        EstadoVehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);
        EstadoVehiculo::firstOrCreate(['nombre' => 'Disponible']);

        // 5. Bodega (Administra el almacén de herramientas y accesorios vehiculares)
        $bodega = Role::firstOrCreate(['name' => 'Bodega']);
        $bodega->syncPermissions([
            'ver inventario',
            'ver bodega',
            'recibir herramientas bodega',
            'gestionar inventario bodega',
        ]);

        // 6. Jefe de Patio (Administra los vehículos en patio, transferencias, entregas-recepciones y ventas)
        $jefePatio = Role::firstOrCreate(['name' => 'Jefe de Patio']);
        $jefePatio->syncPermissions([
            'ver inventario',
            'ver inventario vehiculos',
            'ver historico vehiculos',
            'cambiar ubicacion patio',
            'gestionar entrega recepcion patio',
            'gestionar clientes',
            'vender vehiculo',
            'reservar vehiculo',
            'generar cotizaciones',
        ]);

        // 7. Vendedor (Asesor Comercial estándar)
        $vendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $vendedor->syncPermissions([
            'ver inventario',
            'vender vehiculo',
            'reservar vehiculo',
            'generar cotizaciones',
        ]);

        // 8. Contabilidad
        $contabilidad = Role::firstOrCreate(['name' => 'Contabilidad']);
        $contabilidad->syncPermissions([
            'ver inventario',
            'ver reportes financieros',
            'ver pagos y comprobantes',
            'ver costos vehiculos',
            'gestionar costos vehiculos',
        ]);

        // ==========================================
        // 4. USUARIO ADMINISTRADOR POR DEFECTO
        // ==========================================
        $adminUser = User::firstOrCreate(
            ['email' => '2005maldonado@gmail.com'],
            [
                'name' => 'Administrador',
                'password' => Hash::make('Optimus123'),
                'role_id' => $admin->id,
                'email_verified_at' => now(),
            ],
        );

        if (! $adminUser->hasRole($admin->name)) {
            $adminUser->assignRole($admin->name);
        }
    }
}
