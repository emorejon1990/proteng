# Installations · Equipos de trabajo

## Asignación

Workers acepta uno o más usuarios distintos con rol Worker, Manager o Inst_Manager del guard web. Admin por sí solo no habilita esta selección. Installation Manager sigue siendo individual con las opciones Inst_Manager, Manager y Admin en Installations. La clasificación desde facturas conserva su requisito previo de Inst_Manager como responsable y admite el mismo equipo múltiple.

Installation::workers() y User::workerInstallations() consultan installation_worker. Su clave primaria compuesta evita duplicados. Al eliminar una instalación se retiran sus vínculos. La clave foránea de usuario impide borrar participantes con asignaciones. El listado precarga los integrantes.

InstallationService::create acepta worker_ids o el antiguo worker_user_id individual. El primer integrante queda como contacto principal en worker_user_id. Al editar, updateTeam conserva al principal mientras siga incluido o elige al primero de la nueva selección. Los consumidores deben utilizar el servicio para escribir ambos lados. No crear instalaciones directamente con Eloquent o SQL. Los cambios de equipo no crean órdenes ni clonan pasos. Un participante histórico que perdió su rol se conserva en consulta, pero será necesario corregir la selección para guardar.

## Acceso y concurrencia

My Installation está en Worker, Manager y Customer (para Inst_Manager). Los paneles conservan sus permisos globales. El asistente muestra asignaciones draft, scheduled e in_progress. Abre la última por defecto y permite elegir otra con el parámetro installation. Consulta la pertenencia incluso si el usuario tiene permisos administrativos fuera del asistente. Una sesión abierta pierde acceso si se retira al participante.

La edición de Filament se ejecuta en una transacción. Se bloquean la orden y la instalación, se comprueban el progreso y los IDs originales protegidos por Livewire y se rechazan los cambios obsoletos. El asistente bloquea también el paso, compara notas y estado y evita sobrescribir el trabajo ajeno. Ante un conflicto hay que recargar. No hay actualización en tiempo real. Se conservan el autor del registro de serial y los usuarios de los eventos de orden. Los pasos no tienen una columna de autor.

## Despliegue posterior

1. Revisar los cambios, probar en MySQL/InnoDB y respaldar la base. Verificar que no haya referencias huérfanas y que el nombre installation_worker esté libre. Programar una ventana sin escrituras de instalaciones, incluidas las creadas desde facturas.
2. Publicar la revisión aprobada siguiendo el flujo del proyecto. Con las escrituras aún suspendidas, revisar las migraciones pendientes y aplicar únicamente la nueva con `php artisan migrate --path=database/migrations/2026_12_29_120000_create_installation_worker_table.php --force`.
3. La migración copia el trabajador de cada instalación sin equipo, incluidos completed y canceled. No actualiza las tablas históricas. La consulta siguiente debe devolver cero antes de reabrir.

```sql
SELECT COUNT(*) AS missing_primary
FROM installations i
LEFT JOIN installation_worker w
  ON w.installation_id = i.id AND w.user_id = i.worker_user_id
WHERE w.user_id IS NULL;
```

4. Renovar las cachés de rutas y componentes que utilice el entorno y recargar procesos persistentes que carguen código anterior. Verificar listado, edición, los tres paneles y una instalación histórica antes de reanudar escrituras.

MySQL puede confirmar el DDL antes de copiar datos. Ante un fallo, mantener suspendidas las escrituras y revisar la tabla antes de reintentar. La reversión se bloquea si perdería asignaciones adicionales. No volver al escritor anterior con equipos múltiples activos.

## Validación local del 29 de diciembre de 2026

Se usaron SQLite y datos simulados. Pasaron 181 pruebas en la serie general, incluidas Equipment Reviews, Distribution, producción y Products History. Se repitieron las dos suites de instalaciones con un caso adicional para la fecha de finalización y los pasos históricos. Pasaron 52 pruebas y 601 aserciones. También pasó el caso de clasificación y resincronización de facturas con 16 aserciones. En total son 183 casos distintos, sin fallos finales.

Se comprobó el rechazo de formularios desactualizados, notas en conflicto, acceso ajeno y sesiones abiertas después de una retirada. Las pruebas de Livewire y SQLite no verifican el renderizado en un navegador ni reproducen los bloqueos de InnoDB. Antes de publicar, repetir con dos sesiones simultáneas de administración y dos participantes sobre una instalación simulada en MySQL.
