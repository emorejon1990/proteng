# QuickBooks Online → PROTENG LAB

## Alcance y auditoría

La página anterior sincronizaba Customers y Assets dentro de la petición HTTP. Sync All también importaba facturas directamente. InvoiceBatchSyncService guardaba una sesión, pero avanzar requería llamadas Livewire. El único trabajo programado en routes/console.php movía órdenes. La configuración del repositorio ya incluye jobs, failed_jobs, cache, cache_locks y los controladores database. No se requieren servicios de mensajería adicionales.

La tabla customers y la tabla asset vinculan el ID de QuickBooks sin compañía. Las facturas tienen realm_id. El catálogo admite **una compañía por instalación**. Verificar la procedencia del catálogo antes de fijar QBO_SYNC_REALM. No reutilizarlo para otra compañía. El motor comprueba el token conectado, las facturas y el historial de ejecuciones. El botón de conexión no sustituye esa comprobación.

El scheduler llama cada minuto a QboScheduler. Evalúa primero Customer, después Item y después Invoice. El único worker alterna lotes de las tres entidades bajo QuickBooksSyncLock. No espera una descarga completa del catálogo para leer referencias individuales. La clave única active evita dos ejecuciones activas de la misma entidad. El bloqueo común también protege las herramientas selectivas. Finalizar los lotes antiguos antes de migrar. El muestreo diagnóstico aleatorio sigue separado de las importaciones.

## Lecturas y persistencia

QboReader usa el OAuth de QuickBooksService, la rotación serializada de tokens y exclusivamente GET contra los hosts de Intuit. La renovación OAuth se prepara fuera de la transacción del registro. No activar registros HTTP con cabeceras. Los trabajos solo contienen el ID local de ejecución.

- La primera lectura y la reconciliación usan [consultas ordenadas y paginadas](https://static.developer.intuit.com/output_html/qbo/docs/learn/explore-the-quickbooks-online-api/data-queries.html). Incluyen inactivos. Las páginas guardan IDs y versiones. El procesamiento vuelve a consultar el estado vigente de cada ID. Esto consume más solicitudes que usar los payloads iniciales, evita persistir una copia adicional de los datos personales y permite reanudar con datos actuales. Una página repetida detiene el avance. La paginación por posición no ofrece un snapshot transaccional del proveedor. Revisar ausencias antes de actuar.
- [CDC de Intuit](https://static.developer.intuit.com/output_html/qbo/docs/learn/explore-the-quickbooks-online-api/change-data-capture.html) permite 30 días y hasta 1000 objetos. Se resta el solapamiento al inicio UTC de la última ejecución confirmada. Si el intervalo expira, se usa full. En saturación se consulta la mitad más reciente. La API solo ofrece changedSince, sin fecha final para verificar la mitad anterior. Se marca coverage sin avanzar y se solicita full en el próximo ciclo automático o mediante Retry. Nunca se infiere una eliminación definitiva por ausencia.
- qbo_runs conserva compañía, entidad, modo, inicio, fin, posición de página, checkpoint previo, intervalo, reintentos y resultado. El checkpoint final es started de la última ejecución full o cdc completed, nunca finished ni la fecha de encolado. La restricción active se libera al terminar. qbo_entries conserva IDs, versiones, resultado, intentos y revisión. El resultado y la escritura contable se confirman juntos. Una ejecución parcial conserva el checkpoint anterior. La siguiente consulta recoge también los IDs sin resolver. Si la primera carga es parcial se usa su inicio para detectar cambios y se arrastran los errores, sin declararla confirmada.
- CustomerSyncService y AssetSyncService conservan el mapeo existente. Item solo crea Assets Inventory. No crea productos físicos. InvoiceSyncService e InvoiceRequirements mantienen los filtros de saldo, categoría Product y control físico. Solo se completa un Asset faltante para Inventory validado dentro de Product. Los clientes faltantes se leen por ID. InvoiceEvent conserva el diagnóstico operativo. Las órdenes, Distribution, instalaciones, Equipment Reviews, seriales e historial físico no son destinos de escritura. Una factura vinculada anulada o eliminada requiere revisión. Las ausencias o eliminaciones contables conservan las filas locales. Un conflicto operativo puede coexistir con una ejecución contable terminada.
- La interfaz interna para una futura notificación autenticada es `app(\App\Services\QboEngine::class)->enqueue('Invoice', id: '123')`. También acepta Customer e Item. Verificar primero la compañía del evento. Si devuelve null hay una ejecución activa y el futuro consumidor debe conservar y reprogramar el evento. Una lectura single nunca modifica el checkpoint colectivo. No hay webhook ni suscripción.

## Preparación del VPS

Referencia local verificada con PHP 8.2.12, Laravel 12.66.0 y Filament 3.3.0. Plantillas para Ubuntu 24.04 con MySQL y /var/www/proteng. No se accedió al VPS. Confirmar antes de usar las plantillas el checkout, usuario, binario CLI, PCNTL, zona UTC, MySQL/InnoDB, caché compartida, cron y servicios actuales.

```sh
cd /var/www/proteng
cat /etc/os-release
git status --short --branch
git rev-parse HEAD
command -v php
php -v
php -m | grep -E 'pcntl|pdo_mysql|openssl'
php artisan --version
composer show filament/filament
mysql --version
php artisan migrate:status
php artisan schedule:list
systemctl list-units --type=service | grep -Ei 'queue|scheduler|proteng|cron'
crontab -l
```

Confirmar la versión real del servidor con SELECT VERSION() en la conexión autorizada. No imprimir .env ni credenciales. Guardar SHA, respaldo transaccional y configuración previa. Verificar restauración y ensayar la migración en MySQL aislado. Confirmar que el token y el catálogo corresponden a la misma compañía y que no hay procesos de importación heredados. Mantener la configuración OAuth existente. Variables propuestas para el entorno privado, con el ID verificado en lugar del marcador.

```dotenv
QBO_AUTO_SYNC=false
QBO_SYNC_REALM=<ID_VERIFICADO>
QBO_BATCH=15
QBO_INVOICE_MINUTES=5
QBO_CUSTOMER_MINUTES=30
QBO_ITEM_MINUTES=30
QBO_FULL_DAYS=7
QBO_OVERLAP_SECONDS=120
QUEUE_CONNECTION=database
CACHE_STORE=database
DB_QUEUE_RETRY_AFTER=120
```

El motor fuerza la conexión database y la cola quickbooks. No cambiar los valores globales si afectan otras colas sin revisar su uso. Mantener retry_after mayor que el bloqueo de 85 s y el timeout de 70 s. Lotes de 1 a 25, recomendados de 10 a 25. Verificar la presencia de jobs, failed_jobs, cache y cache_locks.

Solo en una ventana autorizada, con el código revisado y respaldo validado, ejecutar las dos migraciones aditivas y regenerar la configuración.

```sh
php artisan migrate --force --path=database/migrations/2026_12_18_100000_create_qbo_runs.php
php artisan migrate --force --path=database/migrations/2026_12_18_110000_add_qbo_monitoring.php
php artisan config:cache
php artisan schedule:list
```

Usar un único disparador de Laravel. Si ya hay cron o schedule:work, conservarlo. De lo contrario, ejemplo para /etc/cron.d/proteng tras confirmar el usuario. Este cron también ejecuta las otras tareas existentes.

```cron
* * * * * www-data cd /var/www/proteng && /usr/bin/php artisan schedule:run
```

Plantilla systemd en [proteng-quickbooks.service](proteng-quickbooks.service). Revisar rutas y permisos, instalar en /etc/systemd/system únicamente con autorización y ejecutar systemctl daemon-reload y systemctl enable --now proteng-quickbooks. En futuros despliegues usar systemctl restart proteng-quickbooks tras actualizar las cachés. SIGTERM permite terminar el trabajo actual con PCNTL. No reiniciar otras colas. Verificar systemctl status proteng-quickbooks y journalctl -u proteng-quickbooks.

Ensayar primero con una compañía sandbox autorizada, base aislada y una lectura individual conocida. Validar que se finaliza sin navegador y que el segundo intento no duplica operaciones. Revisar cambios, bajas, cantidades, revisión y permisos. Tras aprobación explícita activar QBO_AUTO_SYNC, regenerar config:cache y reiniciar el worker dedicado. Con schedule:work persistente recargar también ese proceso según el procedimiento del VPS. La primera ejecución descarga el catálogo completo. Comprobar los tres checkpoints y el siguiente CDC.

## Monitorización y recuperación

- Filament → QuickBooks Sync requiere Admin sin Customer. Instalar ambas migraciones antes de arrancar el worker. Si ya se utilizó la primera versión del PR, detener ordenadamente el worker antes de la segunda migración. Los resultados anteriores conservan su indicador de revisión. No se inventan conflictos históricos ni motivos de reintento ausentes.
- El panel consulta la cola database y las ejecuciones cada 15 segundos. El scheduler y el panel comparten el mismo cálculo de fechas UTC. Verde indica actividad o éxito, amarillo indica trabajo o revisión, rojo requiere atención y gris indica ausencia de información o automatización desactivada. El latido del worker proviene de la cola quickbooks, incluso cuando está esperando. Caduca a los dos minutos y el del scheduler a los tres. Un trabajo sin avance durante cinco minutos genera una alerta. La conexión se muestra según la compañía configurada, los fallos OAuth y la última lectura real. Abrir el panel no hace llamadas a Intuit.
- Run history pagina diez ejecuciones. Inspect muestra hasta veinte incidentes y veinte resultados con problemas por página. qbo_incidents registra por ejecución el ID afectado, categoría, hora y próximo intento, sin cabeceras, tokens, respuestas ni mensajes remotos. Una recuperación conserva los incidentes históricos. Los errores activos se calculan sobre la última ejecución de cada entidad.
- Las cifras de cada tarjeta corresponden a su última ejecución. Un registro puede estar sincronizado y al mismo tiempo excluido, en revisión o en conflicto. qbo_entries.operation conserva la decisión de ese momento. Open invoice reviews consulta las facturas actuales de la compañía y mantiene visibles las revisiones pendientes aunque CDC no devuelva cambios.
- Revisar los avisos QBO del canal Laravel, php artisan queue:failed y la cola dedicada. Laravel recupera reservas vencidas. Si una continuación desaparece, el scheduler la repone cuando la cola está vacía y hay más de cinco minutos sin progreso. No borrar la caché ni forzar la liberación de un bloqueo activo.
- Transporte, timeout, 5xx y 429 usan hasta cinco intentos con espera exponencial y jitter. Un 429 respeta Retry-After en segundos y frena la compañía. El límite local es 400 lecturas por minuto compartidas por este motor. Las fallas transitorias agotadas en descubrimiento esperan al menos 30 minutos antes de otro ciclo. Revisar oauth y realm antes de reconectar la compañía original. No reemplazar IDs en la base.
- En partial consultar las entradas failed. Los datos inválidos sin cambio de versión quedan en cuarentena durante CDC automático. Corregir el origen o el mapeo autorizado y pulsar Retry failed records. Se repite la ventana no confirmada con sus pendientes. Reconcile recorre las tres entidades. El botón confirma encolado, nunca éxito anticipado.
- Desactivación reversible con QBO_AUTO_SYNC=false y actualización de configuración. Esto detiene nuevos ciclos automáticos. Para detener trabajos pendientes parar el servicio dedicado de forma ordenada. El scheduler puede reponer continuaciones pendientes, pero no las ejecuta. Conservar jobs, qbo_runs y qbo_entries. No ejecutar rollback destructivo. Si hay que revertir código, mantener el worker parado y reconciliar las escrituras posteriores al respaldo.

## Pruebas de aceptación de la ampliación

La suite QboEngineTest emplea respuestas HTTP simuladas y prohíbe conexiones ajenas al simulador. Comprueba la ejecución de las tres entidades con la cola database, la salida del administrador antes de consumir los trabajos, la coincidencia de acciones manuales con el scheduler y las nueve lecturas GET de la carga y el siguiente CDC. La renovación de credenciales OAuth es independiente de las lecturas de datos.

Dos procesos PHP compiten por el mismo bloqueo de base de datos durante una lectura. También se prueban la entrega duplicada, la pérdida de continuación, la caducidad del propietario, los fallos de red y los reintentos. Las pruebas Livewire contrastan los resultados con la base, verifican permisos y comprueban que el historial sigue visible después de recuperarse. La prueba de factura anulada y eliminada compara los datos de órdenes, distribución, productos, seriales, equipo, instalaciones, revisiones y movimientos antes y después.

## Validación local

Usar una configuración de prueba aislada sin bootstrap/cache/config.php heredado. Fijar APP_CONFIG_CACHE a una ruta de caché de pruebas inexistente, APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory: y CACHE_STORE=array. Ejecutar php vendor/bin/pest tests/Unit/QboEngineTest.php y después la regresión. No usar bases de producción.

La suite completa previa a los últimos casos dio 456 aprobadas y 88 fallidas. Los 62 fallos unitarios también aparecen al ejecutar las cuatro suites de facturas sobre el código de d25e1d3, incluidos contratos antiguos de selección fija y Apply. Las 26 pruebas Feature fallan al preparar SQLite por el UPDATE con JOIN de 2026_01_15_010000, reproducido en main. No reactivar Apply ni cambiar clasificaciones para satisfacer contratos antiguos. La ampliación pasó 23 casos y 180 aserciones en QboEngineTest. En la regresión dirigida pasaron 157 pruebas y 1448 aserciones, incluidas esas 23. Se ejecutaron con Pest las suites QboEngineTest, InvoiceBatchSyncTest, QuickBooksOAuthTest, RandomInvoiceDryRunTest, QuickBooksInvoiceDebugTest, InstallationEquipmentIntegrationTest, InstallationInvoiceAssignmentTest, DistributionInvoicePrintTest y ProductionWorkflowTest. Pint y git diff --check pasaron. Esta selección no incluye las suites con fallos heredados. Quedan pendientes MySQL real, carga, comprobación del VPS y una compañía de pruebas autorizada.
