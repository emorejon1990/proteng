# PROJECT_MEMORY

### 2026-12-29 · Varios trabajadores por Installation, solo local

Installation::workers y User::workerInstallations usan installation_worker. La migración aditiva 2026_12_29_120000 copia la asignación anterior para todos los estados. worker_user_id conserva el principal mientras siga en el equipo. InstallationService valida Worker, Manager e Inst_Manager, guarda el equipo en transacción y rechaza ediciones obsoletas. La clasificación desde facturas admite equipos. Installation Manager sigue siendo individual.

My Installation funciona desde Worker, Manager y Customer para los participantes autorizados, sin cambios de roles ni de acceso global. El asistente comprueba la pertenencia al guardar, comparte pasos y seriales y protege la finalización. Las reasignaciones conservan la orden y las fechas históricas. Ver docs/installations.md para migración, comprobación y reversión.

Validación local en SQLite con datos simulados. Pasaron 183 casos distintos sin fallos finales, incluidas regresiones de Equipment Reviews, Distribution, producción y Products History. Pendientes MySQL/InnoDB con solicitudes simultáneas y revisión en navegador. Sin migraciones en la base habitual, publicación ni despliegue.

### 2026-12-29 · Products History, solo local

View muestra todos los eventos del mismo products_id, ordenados por date ASC e id ASC, con número de serie, texto completo escapado, desplazamiento y aviso para descripciones vacías. Admin y Manager pueden consultar. Solo Admin puede editar la descripción y eliminar uno o varios registros. Se retiró Create del encabezado. HistoryResource y HistoryPolicy deniegan el alta manual a todos los roles. No hay ruta de creación y el acceso directo a CreateHistory por Livewire devuelve 403. Sin cambios en modelos, relaciones ni generación automática de eventos.

Validación con SQLite en memoria y datos simulados. Pasaron 11 pruebas específicas y 158 de regresión en producción, instalaciones, distribución e inventario. Pint y git diff --check correctos. Detalles en docs/products-history.md. Sin revisión visual en navegador, commits, acceso a producción ni despliegue para esta tarea.

### 2026-12-28 · PR #9 en producción

Estado final verificado a las 19:40:15 UTC. Desplegado 0aa8b8f0085331ccbbf5305a939dde7665b9b9d1 por avance rápido, sin fusionar main. Tras reiniciar solo el worker, Invoice #8 comenzó a las 19:40:04 desde el checkpoint 19:35:05 y terminó a las 19:40:07. Quedaron confirmados Customer 19:29:04, Item 19:33:03 e Invoice 19:40:04. Automatización habilitada, cron y worker activos, cola vacía, cero jobs fallidos e incidentes, final.check idéntico a before.check. Sigue pendiente observar el ciclo semanal y revisar las tres facturas y el Asset indicados abajo.

CDC automático confirmado en #4 Customer 19:29:04, #5 Invoice 19:29:05, #6 Item 19:33:03 y #7 Invoice 19:35:05 UTC. Cero errores, pendientes o reintentos. Las 25 tablas operativas mantuvieron sus controles. Se observó un intervalo de seis minutos al conservar los segundos del worker en el cálculo del próximo minuto de cron. QboScheduleTest pasó cuatro casos y siete aserciones para corregir el cálculo sin alterar checkpoints ni esperas de error.

Segunda salva antes de la corrección en el subdirectorio pre-cadence del respaldo original, 19:36:10 UTC, SHA 67e6f36. mysql.sql.gz 288931 bytes, SHA-256 6833e3fab8a19f58f0991878bd45a72f09cfbe401792443c2bb89a43090934d6. project.tgz 79516144 bytes, SHA-256 ec72435cad26649971eb0bbdeef840c83a0d36eca850eb3d54a0eb3695f5e0ce. Comprobados listado de tablas, gzip, archivos clave y SHA256SUMS. Para revertir solo el ajuste de frecuencia usar el SHA de esta segunda salva y reiniciar el worker dedicado sin tocar datos.

Tras una interrupción de autenticación SSH se recuperó el acceso con el perfil guardado. Se verificaron de nuevo el SHA, la cola vacía, la automatización apagada y las 25 comprobaciones operativas antes de comenzar. La carga inicial se ejecutó en 67e6f36.

Primera carga real por etapas, 28 de diciembre UTC, sin checkpoint previo. Customer #1 de 18:58:07 a 19:02:23, 11 creados, 234 actualizados y 90 sin cambios. Total local 335, de ellos 333 activos. Item #2 de 19:02:47 a 19:04:47, 91 creados, 47 actualizados y 74 excluidos de 212 remotos. Un Asset local adicional con referencia no numérica quedó marcado missing para revisión y se conservó. Total 144 Assets, 139 con referencia. Invoice #3 de 19:05:23 a 19:28:02, 11 creadas, 19 actualizadas, 413 excluidas sin importar y tres para revisión por estado de pago desconocido con categoría válida. De las 30 sincronizadas, 20 fuera de alcance y diez sin clasificar, cero vinculadas a órdenes. No se cambiaron estados manualmente. Consultar las ejecuciones #2 y #3 en Run history. No confundir el total de 433 exclusiones operativas con las 413 omitidas.

Después de cada etapa el conjunto de CHECKSUM TABLE coincidió con before.check. Se habilitó QBO_AUTO_SYNC=true, se regeneró la configuración y se reinició solo proteng-quickbooks.service con cola vacía. El PID cambió y se observaron ciclos CDC iniciados por cron sin navegador. Configuración Invoice 5 minutos, Customer e Item 30 minutos y full cada 7 días. Desde 0aa8b8f el intervalo ordinario se calcula desde el minuto de inicio y el checkpoint conserva los segundos. La comprobación del panel se limitó al cálculo real de QboMonitor, las rutas protegidas y la redirección al login con HTTP 200. Sin fallos inducidos ni prueba real de reintentos.

Auditoría SSH de proteng-lab, /var/www/proteng. Ubuntu 24.04.3, nginx, PHP-FPM y CLI 8.3.6, Laravel 12.69.3, Filament 3.3.0, MySQL 8.0.46, proteng_db con 56 tablas InnoDB. Cron www-data ya ejecutaba schedule:run cada minuto. Queue y caché database. Sin jobs ni bloqueos QuickBooks vigentes. La sesión antigua de facturas conservaba estado running desde el 4 de diciembre, fuera de su reserva de diez minutos. Una compañía OAuth coincidía con las facturas.

Respaldo del 28 de diciembre a las 18:51:16 UTC en /var/backups/proteng-20261228T185116Z, directorio 0700, archivos 0600. mysql.sql.gz de 226046 bytes, SHA-256 dba9861b0e42ea56a611345c8b0d3d8987e6a064f1c08542e2ef7d92e1d37ef1. project.tgz de 67384874 bytes, SHA-256 e45ddf18a38f87c0061b08de8f35324f8311f86e51657005b02f900c2e60d3a1. Ambos comandos terminaron con código cero. Verificados gzip, manifiesto SHA256SUMS, tablas del volcado y comparación tar de storage/app y configuración clave. Sin ensayo de restauración ni copia externa verificada. RECOVERY.txt en el directorio de respaldo explica cómo detener el worker, volver a main en el SHA previo y recuperar selectivamente configuración y archivos. Antes de importar el volcado preservar y conciliar las operaciones posteriores y la rotación OAuth. No restaurar automáticamente.

Se pasó de main d25e1d3154b38642c314193739e8f34bd9c782f3 a feature/quickbooks-auto-sync 67e6f36231820e609adb232f2d2b38a5fb5ab8bf sin fusionar. Se conservaron composer.lock y deploy.sh locales y se verificaron sus hashes. Aplicadas 2026_12_18_100000_create_qbo_runs y 2026_12_18_110000_add_qbo_monitoring. Regeneradas cachés de configuración y vistas. Unidad proteng-quickbooks.service habilitada y activa con latidos de scheduler y worker. Sin segundo cron. Automatización inicialmente apagada, compañía fijada y lote de diez.

Lecturas GET reales tras renovar OAuth por un 401 inicial. QuickBooks devolvió 335 Customers, 212 Items y 446 Invoices. Antes de importar había 324 clientes, 53 Assets (48 con referencia) y 19 facturas (13 excluidas, seis sin clasificar y cero vinculadas). before.check registra comprobaciones de 25 tablas operativas. Acceso HTTP público protegido con redirección al login. Sin validación visual autenticada. Para webhooks quedan firma, persistencia y reentrega de eventos sobre el motor individual con CDC de respaldo.

### 2026-12-18 · QuickBooks Auto Sync

Ampliación del PR #9 en feature/quickbooks-auto-sync. Aplicar después de la migración inicial 2026_12_18_110000_add_qbo_monitoring.php antes de arrancar la cola. Agrega qbo_entries.operation y qbo_incidents para distinguir resultados operativos, errores contables y reintentos recuperados. El panel consulta la cola real, latidos del worker y scheduler, historial paginado y conflictos abiertos incluso tras un CDC vacío. La caducidad del bloqueo se verifica antes de confirmar. Se ensayaron dos procesos PHP con bloqueo compartido de base de datos y las tres entidades con nueve GET simulados tras cerrar la sesión. La ampliación pasó 23 pruebas del motor con 180 aserciones, incluidas en la regresión dirigida de 157 pruebas con 1448 aserciones. Pint y git diff --check aprobados. Las limitaciones de la suite completa anterior siguen documentadas. Sin fusión, despliegue ni activación real.

Entrega C. Filament muestra el historial y el progreso de la cola quickbooks. Sincronizar, reconciliar y reintentar requieren Admin sin Customer. QBO_AUTO_SYNC está desactivado por defecto. La guía docs/quickbooks-auto-sync.md incluye configuración, recuperación, límites CDC y el servicio systemd propuesto. En la regresión aislada anterior pasaron 456 y fallaron 88. Se reprodujeron en main los 62 fallos unitarios y el error de migración que impide preparar las 26 pruebas Feature. Pendientes MySQL, comprobación del VPS y sandbox autorizado.

Entrega A. Motor y planificación.

Entrega B. Descubrimiento paginado y lecturas individuales GET. Las entradas persisten sin tokens ni payloads. Los errores permanentes se conservan por versión mientras continúa CDC. El reintento manual vuelve a leer el intervalo pendiente. Un tope de 1000 exige reconciliación porque changedSince carece de límite superior. Las ausencias y eliminaciones quedan en revisión. Pruebas HTTP simuladas sobre SQLite verifican la protección de operaciones vinculadas y el reinicio tras cortes.

Rama feature/quickbooks-auto-sync desde d25e1d3. El catálogo local no separa compañías. El motor exige QBO_SYNC_REALM, usa el bloqueo compartido y reutiliza importadores y filtros. La migración 2026_12_18_100000 agrega qbo_runs y qbo_entries. Solo una ejecución completa o CDC terminada confirma su hora inicial UTC. El método enqueue con ID permite lecturas individuales futuras sin avanzar el cursor global. Sin endpoints ni escrituras remotas.

## Fase 9.3 — Invoice y Packing Slip locales

- Rama de trabajo `phase-9.3-invoice-packing-slip-pdf`, desde `main` en `eeac374`. Se implementaron los dos PDF US Letter con Blade y el Dompdf instalado, a partir de `Invoice 1466.pdf` y `Packing slip 1466.pdf` de QuickBooks Online. El Invoice coloca los cuatro bloques informativos en una fila. Ambos usan el logotipo extraído del original y recursos de imagen locales.
- Las rutas locales son `invoices.local-pdf` e `invoices.packing-slip`. Usan la política de Invoice existente y, en Distribution, la autorización contextual de la Work Order. Las acciones se muestran en Invoices, el detalle de Work Order autorizado y el editor de Distribution. `invoices.pdf` conserva la descarga original de QuickBooks.
- El contenido viene de Invoice e InvoiceLine locales, incluidos servicios fuera del filtro operativo y las líneas de grupos guardadas en el payload. El Packing Slip imprime Service, Description y Qty. El Invoice usa importes persistidos y presenta subtotal, impuestos y descuentos cuando están disponibles y aplican. Los campos opcionales se muestran solo con datos disponibles. El enlace View and pay requiere una URL HTTPS de Intuit almacenada en el payload. Los iconos se muestran según los métodos registrados.
- Los datos corporativos y la dirección para cheques se tomaron de la referencia y se mantienen en `config/invoice_documents.php`. Dompdf genera los documentos sin cargar recursos remotos. Las rutas locales no usan el gateway de QuickBooks.
- Las muestras quedaron en `storage/app/Invoice 1466-local.pdf` y `storage/app/Packing Slip 1466-local.pdf`. MySQL local rechazó la conexión, por lo que se reconstruyó la muestra con los datos visibles del original. Se compararon las páginas renderizadas, incluidos logotipo, columnas, cinco líneas, cantidades, seriales y total de USD 1,600.00. El Invoice ocupa dos páginas y el Packing Slip una. Un caso de 60 líneas validó encabezados repetidos, una dirección larga, campos opcionales vacíos y texto HTML escapado. Las páginas de continuación tienen el margen de Dompdf. Se presentan los siete iconos de pago respaldados por los métodos modelados, frente a ocho en el original.
- Para desplegar tras la revisión, incluir `resources/pdf/invoice/` y `config/invoice_documents.php` en la publicación habitual, regenerar las cachés con `php artisan optimize:clear` y aplicar `php artisan optimize` si lo usa el servidor. Verificar las acciones locales y la descarga original con una factura importada y una Work Order vinculada. No se requieren migraciones, paquetes nuevos ni cambios de sincronización.
- Validación automatizada en SQLite: 99 pruebas de impresión, Distribution, Installation y Refill, más 3 pruebas enfocadas de Invoice. La suite completa InvoiceIntegrationTest tuvo 49 aprobadas y 32 fallos, todos reproducidos en main (48 aprobadas y 33 fallos, incluido el caso anterior de Packing Slip que se sustituyó). PHP lint, Pint en los archivos PHP nuevos y git diff --check pasaron.

## Distribution - permiso Retirar

La rama fix/distribution-withdraw-permissions parte de origin/main en 6116be3. Retirar una reserva requiere Admin o Manager en DistributionSelectionService::remove, antes de iniciar la transaccion. La vista usa la misma decision de permisos y exige una orden abierta. Los roles mixtos con Admin o Manager conservan el permiso de ese rol.

Sin migraciones ni dependencias funcionales con Equipment o Installation. PROJECT_MEMORY.md puede requerir combinar las secciones al integrar. Pendiente de validar Admin, Manager, Worker, llamada Livewire directa, orden ajena y regresion de escaneo y confirmacion. Las pruebas existentes que esperan que Worker retire una reserva deben alinearse con la nueva regla durante la fase de validacion.

## Equipment - identificador flexible

La rama feature/equipment-flexible-identifier parte de origin/main en 6116be3. Equipment Identifier admite texto opcional de hasta 255 caracteres, sin formato VIN ni unicidad porque el valor puede venir de distintos clientes. Se expone en el formulario compartido, detalle de solo lectura y listado con busqueda. Se conservan brand, model y company. Installation usa equipment_id y conserva sus relaciones con Customer y Work Order.

Pendiente aplicar 2026_11_27_100000_add_identifier_to_equipment_table.php antes de habilitar el recurso actualizado. La migracion agrega una columna nullable y deja los registros historicos sin identificador. El rollback elimina el campo y sus valores. Sin dependencia funcional de las otras ramas. Al integrar con trazabilidad, combinar las acciones de EquipmentResource y las secciones de PROJECT_MEMORY.md. Pendiente validar valores vacios, VIN y codigos libres, creacion, edicion, detalle y busqueda.
## Trazabilidad de productos instalados

La rama feature/installation-product-traceability parte de origin/main en 6116be3. El Worker asignado puede registrar por serial desde el asistente con un lector que escribe en el campo. Los perfiles autorizados para editar la Installation pueden registrar en su detalle. La operacion exige Installation y Work Order activas para nuevos registros. Admite Stock disponible segun los filtros actuales de Distribution o una distribucion completada, vigente y destinada al mismo cliente. El registro conserva cliente, Equipment, Installation, Work Order, serial, fecha y usuario.

Se reutiliza installed_products, la relacion del producto, los registros historicos de Distribution y la tabla history. La transaccion bloquea la Work Order, Installation y producto, aplica las reglas de inventario, registra la asociacion, mueve el producto a Installed y escribe el historial. Se conservan el estado de calidad, la orden original de produccion y la distribucion anterior. Reescanear la misma unidad en la misma Installation devuelve el registro existente. Los registros historicos se conservan y los productos con uno de ellos requieren revision antes de otra instalacion. No se inventan garantias para nuevos registros.

Pendientes las migraciones 2026_11_27_110000_add_traceability_to_installed_products_table.php y 2026_11_27_111000_add_installed_location.php. La primera agrega relaciones opcionales e indice unico por instalacion y producto. La segunda incorpora Installed al catalogo cuando falta, usando el almacen de Stock. Si existen ubicaciones homonimas, la migracion requiere resolver la ambiguedad antes de avanzar. Los registros existentes quedan sin cambios. Se requiere un plan de rollback que preserve datos.

El producto muestra fecha de ensamblaje cuando existe, historial y asociaciones. Equipment usa brand y model y expone sus productos en una accion de consulta. El detalle de Installation y el asistente muestran los productos asociados. No se agrega un flujo de desinstalacion ni de reinstalacion. Una Installation historica sin Work Order valida no admite nuevos registros desde este flujo. La regla de Stock reutiliza DistributionSelectionService de main y es independiente del cambio Retirar. Al combinar con Equipment, conservar ambas acciones en EquipmentResource y las tres secciones de PROJECT_MEMORY.md. Pendiente validar roles, concurrencia por serial, rollback, distribuciones de otros clientes, ubicacion, historial y pantallas.


## Integración conjunta

Se retuvieron ambas acciones de Equipment y se combinaron las notas de las tres ramas. La migración del catálogo agrega o reutiliza ubicación y estado Installed. La transición mantiene los indicadores de calidad y la orden original de producción. Las tres migraciones de esta integración siguen pendientes en producción.

### Despliegue de la integración

Se requiere la sesión autorizada del VPS actual y la ruta activa de Laravel. El repositorio documenta la regeneración de cachés en docs/quickbooks-oauth.md. No registra un alias SSH, una ruta activa ni un proveedor de backups verificable desde este workspace.

Antes de publicar, identificar el checkout y la versión PHP que utiliza la instalación activa. Revisar el estado de Git y las migraciones. Con las credenciales ya configuradas para backups, guardar un dump MySQL transaccional fuera del directorio público y verificar una restauración en una base aislada. Consultar en producción, en modo solo lectura, que exista una sola ubicación Stock resoluble, que Installed no sea ambiguo en locations ni en status y que no haya restricciones o columnas duplicadas por una ejecución parcial.

Si el VPS ya usa un perfil MySQL para respaldos, generar el dump con los valores autorizados y restaurarlo con el perfil de pruebas en una base aislada ya preparada. Los perfiles y rutas se obtienen del procedimiento del VPS.

```bash
umask 077
mysqldump --login-path="$PROTENG_BACKUP_LOGIN" --single-transaction --routines --triggers --events --no-tablespaces "$PROTENG_DB_NAME" > "$PROTENG_BACKUP_FILE"
test -s "$PROTENG_BACKUP_FILE"
mysql --login-path="$PROTENG_RESTORE_LOGIN" "$PROTENG_ISOLATED_RESTORE_DB" < "$PROTENG_BACKUP_FILE"
```

Desde la aplicación activa, y después de comprobar el respaldo y el commit de main, usar la ventana de mantenimiento del VPS y su procedimiento habitual. Para un checkout Git directo, los comandos siguientes presuponen un árbol limpio, que la rama activa es main y que se confirmó el SHA aprobado.

```bash
cd "$PROTENG_APP_DIR"
git status --short --branch
git fetch origin main
git rev-parse origin/main
php artisan migrate:status
php artisan down
git merge --ff-only origin/main
php artisan migrate --force --path=database/migrations/2026_11_27_100000_add_identifier_to_equipment_table.php --path=database/migrations/2026_11_27_110000_add_traceability_to_installed_products_table.php --path=database/migrations/2026_11_27_111000_add_installed_location.php
php artisan optimize:clear
php artisan optimize
php artisan migrate:status
php artisan up
```

Detener la secuencia ante un error. Las migraciones de trazabilidad requieren una estrategia de reversión que preserve los datos. Tras el despliegue, comprobar la carga de la aplicación, las vistas de Equipment e Installation, la visibilidad de Retirar según roles y el estado de las migraciones mediante consultas de solo lectura. No enviar formularios ni generar movimientos de prueba en producción.

### Validación de la integración

PHP 8.2.12 y SQLite aislado. Se aplicaron las tres migraciones a los fixtures de las pruebas focalizadas. Pasaron 62 casos con 532 aserciones al combinar Installation/Equipment, Distribution, impresión de documentos e Installation con Invoice. Incluye Stock, despacho al cliente correcto, rechazo de otro cliente, escaneo duplicado, rollback del movimiento y auditoría, vistas de historial y dos procesos concurrentes sobre el mismo serial. La concurrencia de este entorno usa SQLite y queda pendiente validar los bloqueos de InnoDB.

Pest informó 427 aprobadas y 88 fallos en la ejecución general. Los fallos de Invoice y de la migración histórica de Work Orders en SQLite se reprodujeron en una copia aislada de main 6116be3. El informe general se ejecutó antes de incorporar el caso concurrente, que pasó en el lote focalizado final. Se corrigieron la reproducción del fixture de Equipment y el reconocimiento de asignaciones ya liberadas de productos despachados. Quedan pendientes las migraciones y la verificación del VPS operativo tras confirmar acceso, ruta y respaldo restaurable.

### Intento de despliegue de producción — 2026-11-27

Se verificó que origin/main apunta al commit autorizado 4d032f659909874bd50b9fe87f37f966bbccddd1, que integra el PR #4. Se revisaron las tres migraciones del commit y se comprobó que el merge no cambia las rutas ni las plantillas PDF de la Fase 9.3 ni los lockfiles de dependencias.

Despliegue bloqueado antes de conectar. En esta sesión no se identificó una conexión SSH autorizada y verificable para PROTENG LAB. El alias SSH visible no está vinculado al proyecto. La ruta activa, el commit anterior, los servicios y el esquema MySQL de producción quedan sin verificar. No se creó un respaldo, no se actualizó código en el VPS y no se ejecutó ninguna de las tres migraciones. Retomar desde la identificación del VPS con su alias autorizado o desde una sesión existente, verificar un respaldo restaurable antes de avanzar y mantener pendiente la prueba concurrente de InnoDB en un entorno aislado.

## Fase 9.4 — estado y estabilización

El propietario confirma el despliegue manual del PR #4 en el servidor proteng-lab, ruta /var/www/proteng, con main en 4d032f659909874bd50b9fe87f37f966bbccddd1. Reportó las tres migraciones de Equipment Identifier, relaciones de trazabilidad y catálogo Installed aplicadas correctamente, y todos los pasos de php artisan optimize como DONE. Este reporte sustituye el estado pendiente del intento anterior. La existencia de un respaldo restaurable previo sigue sin confirmar.

La revisión identificó dos defectos. EditInstallation permitía cambiar cliente o equipo después de registrar un producto, dejando la ficha y la asignación en desacuerdo con la trazabilidad y bloqueando escaneos posteriores. La edición ahora comparte el orden de bloqueo con el registro y rechaza el cambio antes de guardar. Los demás campos siguen editables. Distribution pedía a Worker retirar una reserva inválida aunque el rol carece de ese permiso. El mensaje ahora indica solicitarlo a Admin o Manager. Equipment Identifier y la visibilidad de Retirar conservan su implementación. La corrección no requiere migraciones.

El propietario conserva el acceso y la operación del VPS. Durante la Fase 9.4 no se accedió a producción ni se repitió el despliegue. El reporte del propietario avala instalación y migraciones, no el comportamiento de las pantallas. Quedan pendientes la comprobación visual de Equipment, el historial de Installation y la visibilidad de Retirar con cuentas autorizadas; también la prueba de concurrencia MySQL/InnoDB en un entorno aislado.

Validación directa de Fase 9.4: 63 pruebas y 550 aserciones en SQLite aislado. Pasaron la edición protegida de Installation, los casos de Equipment, los permisos y el mensaje de Distribution, los PDF y la vinculación Installation–Invoice. PHP lint y git diff --check pasaron.

## Fase 9.5 — Assign Invoice y QuickBooks

Base origin/main de62cd477457abd48520f40b21b02200d3a1b05e con las fases 9, 9.1, 9.3 y 9.4. Se revisaron Invoice, InvoiceLine, WorkOrder, Installation, la política assignInvoice, el recurso Filament, los filtros, el importador y el servicio de lotes. Assign Invoice ya relacionaba facturas con instalaciones existentes, incluso completadas. Faltaba alinear la búsqueda con la validación del servidor y manejar el reintento de la misma relación.

La búsqueda por número conserva etiquetas con cliente, fecha y QuickBooks ID. El selector y la transacción comparten la validación de cliente, factura importada vigente y requisitos físicos mapeados. Se admiten facturas pagadas cuando son elegibles para asociar una instalación existente. Admin y Manager conservan permisos. El reintento del mismo vínculo devuelve la factura sin duplicar eventos. La transacción usa bloqueos de filas y los índices únicos existentes en Invoice.quickbooks_id, Invoice.work_order_id y el par InvoiceLine.invoice_id/line_number. No se crean órdenes, instalaciones ni migraciones.

QuickBooks sigue actualizando datos contables y el importador preserva asociación, clasificación y snapshot local. Un reintento comprueba el mapeo actual aun con payload idéntico cuando la revisión identifica un problema de Asset. Las revisiones históricas sin ese diagnóstico conservan el estado si el origen y los filtros no cambian. Cuando solo se reprocesa el mismo payload se conservan los IDs de sus líneas. Los lotes cuentan las facturas importadas con revisión o conflicto dentro de review. Las transacciones de importación y checkpoint, el lock compartido y la validación de empresa siguen en uso.

Para investigar los casos reportados, abrir Admin > QuickBooks > Invoice Sync Events y filtrar Filter review. Revisar QuickBooks ID, Invoice No. y motivos. Los eventos antiguos sin número conservan el ID. Para facturas ya importadas, filtrar Requires Review o Sync Conflict en Invoices y abrir el detalle. Los diagnósticos distinguen datos de pago, referencias o categorías, grupos y otros tipos no compatibles, mapeos de Asset ausentes, duplicados o incorrectos, cantidades físicas y cambios de cliente, requisitos o anulación. No se conocen los identificadores de las tres facturas históricas. Si hay un mapeo inequívoco, el administrador puede corregirlo mediante el flujo existente y ejecutar Sync Invoices para reevaluar. Los conflictos de operaciones vinculadas se revisan manualmente.

Sync ALL recorre Customers, Invoices y Products en una sola operación. Se valida Admin antes de cualquier llamada y se desglosan sincronizadas, excluidas, en revisión y fallidas. La migración del botón completo a un coordinador persistente queda para una rama independiente: implementar fases por entidad con cursor y resultados propios, delegar Invoice al lote existente y conservar la exclusión mutua, identidad de empresa y contratos de clientes y productos. Probar reanudación independiente en cada fase antes de reemplazar el flujo actual.

Validación en SQLite aislado, con QuickBooks simulado. Pasaron 42 pruebas focalizadas (318 aserciones) y 152 de regresión (1436 aserciones), entre ellas concurrencia SQLite, filtros, checkpoint, estados, PDF y flujos de inventario. Las cuatro suites históricas de Invoice reportaron 76 aprobadas y 62 fallos, todos presentes por nombre en la ejecución base de main de la integración anterior. La concurrencia MySQL/InnoDB y la identificación de los registros reales siguen pendientes. Las correcciones no se desplegaron.

## Equipment físico, catálogos y propiedad

Base 0b31dc5709fdf9a913be381a317709272cb999f1 en feature/equipment-brand-model-ownership. Equipment conserva el ID, las columnas históricas brand, model, company e identifier, y sus relaciones con Goods, Assets, Manual, Installation y productos instalados. Equipment Identifier sigue siendo el campo libre para VIN, serial del fabricante u otro código, con 255 caracteres, opcional y sin unicidad.

Los catálogos Equipment Brand y Equipment Model comparan claves normalizadas por espacios y mayúsculas. El índice del modelo incluye la marca. Admin y Manager administran catálogos y máquinas. La creación exige propietario y registra la asignación inicial. Para Equipment importado el propietario queda sin asignar hasta revisión. La transferencia registra anterior, nuevo, responsable, fecha y motivo, conserva el historial y se serializa con la creación de Installation mediante el bloqueo de Equipment. Se bloquea con una instalación activa y ante una transferencia redundante. Las instalaciones nuevas exigen el cliente propietario actual. El detalle y la búsqueda de Installation distinguen las máquinas mediante identificador, propietario e ID. La edición de Equipment protege modelo e identificador cuando ya existe trazabilidad.

Las instrucciones se administran en Equipment Models. Las guías iguales se copian una sola vez por modelo. Se ignoran máquinas sin guía al comparar versiones existentes. Las guías diferentes se preservan en sus máquinas y el modelo queda marcado para revisión. En Original machine guides se puede consultar el contenido previo y su referencia de imagen. Para habilitar un modelo divergente, un administrador debe preparar una guía común y cerrar la revisión. Installation copia la guía vigente para el nuevo registro y conserva los pasos de instalaciones anteriores. Los manuales originales mantienen su relación con Equipment y pueden compartirse con un modelo sin duplicar el contenido. Manuals permite filtrar por máquina y mostrar sus manuales y los compartidos por modelo.

Migraciones pendientes en producción

- 2026_11_27_120000_create_equipment_catalog_and_ownership.php crea catálogos, pasos por modelo e historial, y agrega referencias y datos opcionales a Equipment y Manual.
- 2026_11_27_121000_backfill_equipment_catalog.php normaliza y vincula los datos existentes en una transacción. Los valores vacíos o superiores al tamaño del catálogo quedan con equipment_model_id NULL; las variantes de espacios y mayúsculas comparten una clave. Conserva los IDs, los propietarios desconocidos, los textos originales y todas las guías por máquina. No reescribe instalaciones.

Despliegue posterior por el propietario. Confirmar el esquema y ensayar las dos migraciones sobre una copia MySQL/InnoDB aislada restaurada desde un respaldo verificable. Guardar un punto de recuperación del código y el respaldo completo antes de la ventana de mantenimiento. Registrar los conteos de Equipment, Installation, InstalledProduct y Manual antes y después. Revisar los equipos con equipment_model_id IS NULL o customer_id IS NULL y los modelos con guide_needs_review = 1. Resolver propietarios y guías con los registros autorizados antes de utilizarlos en instalaciones nuevas. Las migraciones no implementan rollback destructivo. Ante fallo detener la publicación, conservar el respaldo y evaluar restauración o corrección hacia adelante. Volver al binario anterior después de crear manuales exclusivos de modelo requiere revisar compatibilidad y reconciliar las escrituras hechas después del corte.

Para integrar feature/installation-flow-validation, actualizarla desde main después de integrar Equipment y resolver los cruces en InstallationResource, CreateInstallation e InstallationService. Conservar las validaciones de propietario, la copia del modelo para nuevas instalaciones y los pasos ya guardados. Repetir pruebas de instalación, transferencia, trazabilidad y clasificación local de Invoice con los modelos y propietarios de prueba.

Validación aislada en SQLite: 92 pruebas y 986 aserciones. Cubren migración de registros existentes, formularios de catálogo y Equipment, filtros dependientes, transferencias y permisos, conservación de instalaciones y seriales, divergencias, carga de guía desde Installation, manuales por modelo y regresiones de Assign Invoice, Distribution y documentos. No se encontró una conexión MySQL/InnoDB aislada configurada. No se ejecutaron migraciones ni operaciones en producción.

### Cierre de Equipment, PR #7 — 2026-12-01

Company nació como texto obligatorio sin clave foránea ni definición de negocio. El modelo original no lo interpreta y los usos de aplicación lo muestran o guardan desde Equipment. Los fixtures alternan PROTENG, Buyer y otros valores; esa evidencia no identifica fabricante ni propietario. Se conserva la columna y su contenido histórico bajo Legacy company value. El alta ya usa Customer y omite Company. El servicio guarda una cadena vacía en altas sin valor para mantener la compatibilidad con la columna NOT NULL.

La validación de Equipment en InstallationService es compartida por la creación directa y la clasificación local de Invoice. Con el esquema de catálogo migrado exige propietario actual, coincidencia del cliente, modelo válido, revisión cerrada y al menos un paso. Se comprueba antes de crear Work Order o Installation. Los flujos previos al esquema mantienen compatibilidad y deben quedar fuera de servicio durante el corte. No se agregaron migraciones. La de esquema usa claves foráneas restrictivas para catálogos, propietarios e historial. El backfill sigue siendo transaccional y solo procesa máquinas sin modelo; una repetición no duplica los pasos ni pisa guías aprobadas. No se usa migrate:rollback como mecanismo de recuperación.

#### Despliegue y recuperación por el propietario

1. Integrar primero el PR y acordar una ventana sin escrituras. Registrar SHA activo y la lista de migraciones, y guardar conteos de Equipment, Installation, InstalledProduct, Manual y pivotes. Respaldar también el almacenamiento persistente de imágenes y manuales, y conservar el punto de recuperación de la aplicación. Preservar configuración y secretos por el procedimiento habitual.
2. Usar el mecanismo de backup MySQL ya autorizado, con destino privado, fuera de la raíz web, y verificar nombre, tamaño e integridad. Si se usa un perfil MySQL preexistente, ejecutar en una sesión autorizada con las variables definidas por el propietario. Restaurar en una base aislada y verificar conteos, claves foráneas y una muestra de guías, manuales y seriales antes de autorizar el corte.

```sh
umask 077
mysqldump --login-path="$PROTENG_BACKUP_LOGIN" --single-transaction --routines --triggers --events --no-tablespaces "$PROTENG_DB_NAME" > "$PROTENG_BACKUP_FILE"
test -s "$PROTENG_BACKUP_FILE"
sha256sum "$PROTENG_BACKUP_FILE"
mysql --login-path="$PROTENG_RESTORE_LOGIN" "$PROTENG_ISOLATED_RESTORE_DB" < "$PROTENG_BACKUP_FILE"
```

3. Ensayar las dos migraciones sobre esa copia MySQL/InnoDB. Revisar tipos, claves foráneas y el cambio de manuals.equipment_id a nullable. Confirmar conteos e IDs y consultar máquinas sin modelo ni propietario y modelos con guide_needs_review. Con el ensayo y la restauración aprobados, publicar desde el procedimiento habitual del VPS en mantenimiento y aplicar las migraciones de este PR en orden.

```sh
php artisan migrate:status
php artisan migrate --force --path=database/migrations/2026_11_27_120000_create_equipment_catalog_and_ownership.php --path=database/migrations/2026_11_27_121000_backfill_equipment_catalog.php
php artisan migrate:status
php artisan optimize
```

4. Si falla una migración, mantener mantenimiento, registrar el punto exacto y comprobar tablas, columnas, índices y migrations antes de cualquier reintento. MySQL puede confirmar DDL aunque falle el resto. Si no es seguro corregir hacia adelante, restaurar el punto de recuperación verificado mediante el procedimiento del propietario, incluyendo el código y almacenamiento compatibles. Si hubo escrituras después del corte, reconciliarlas con el respaldo antes de restaurar sobre una base activa. Tras confirmar esquema, catálogos y disponibilidad, levantar mantenimiento.

Validación de cierre: 243 pruebas y 2087 aserciones aprobadas en SQLite aislado en Equipment/Installation, asignación y clasificación de Invoice, lotes, navegación, PDF, Distribution, Production, Quality, Refill Prod y OAuth. Se verificó el backfill repetido y la preservación de un manual previo a la migración. No había una conexión MySQL/InnoDB aislada configurada. Quedan pendientes el ensayo de las migraciones, la restauración y la validación de bloqueos en MySQL antes de desplegar. Sin cambios en producción.

## Equipment Review de campo — 2026-12-03

Base origin/main 3d8bc48 en feature/equipment-review. El módulo registra la inspección del sistema THIA, sus fijaciones y el circuito asociado. Reutiliza Equipment, Customer, InstalledProduct, Products, Invoice, el catálogo de inventario y History. No hay un indicador de THIA separado en InstalledProduct. El alcance de la visita usa los productos instalados activos vinculados a ese Equipment, no productos sueltos ni filas antiguas sin Equipment relacionado.

La migración 2026_12_03_100000_create_equipment_reviews.php crea equipment_reviews y equipment_review_items y agrega removed_at nullable a installed_products. Una visita toma un snapshot de serial, modelo y fecha de instalación. Admin y Manager ven todas las visitas y pueden vincular facturas importadas del cliente del snapshot. Worker crea y atiende sus propias visitas. Se admite una visita abierta por Equipment. Una Invoice local puede asociarse a varias visitas y se puede añadir después del cierre. Se preservan el Equipment, su historial y los datos contables.

Guardar borrador persiste hallazgo, acción, estado final, observaciones y fotos por comprobación. Las fotos quedan en el disco local privado con prefijo equipment-reviews y el ID de visita. Se puede cerrar cuando todas las comprobaciones aplicables están registradas. El cierre conserva actor y fecha, congela resultados y admite defectos documentados pendientes. El sonido se comprueba físicamente solo si existe. No hay pesaje ni control del circuito desde la app.

La sustitución requiere guardar primero un defecto. La operación usa una transacción y bloquea Equipment, revisión y productos. El serial de reemplazo debe estar disponible en Stock, carecer de historial de instalación y ser del mismo Asset. La fila instalada anterior conserva sus referencias y registra removed_at. La nueva se vincula mediante el ítem de revisión, sin crear Installation ni Work Order ficticias. El producto retirado va a la ubicación Review y el estado existente InProcess, sin asociación a una orden de Review de producción. History guarda ambos seriales y el pendiente de evaluación en oficina. El listado Has field returns permite localizar las visitas con devoluciones. El flujo de oficina, recepción, reparación y reciclaje posterior no está automatizado: ReviewWorkOrderService recibe rechazos de ciclos de producción y no debe reutilizarse para fabricar un rechazo de campo.

Despliegue posterior por el propietario. Ensayar en MySQL aislado, confirmar catálogos existentes Stock, Installed, Review, Ready e InProcess, y comprobar permisos y almacenamiento privado. Guardar una copia recuperable de MySQL y de storage/app/private, ensayar la restauración aislada y registrar el SHA previo. En ventana de mantenimiento aplicar únicamente php artisan migrate --force --path=database/migrations/2026_12_03_100000_create_equipment_reviews.php y regenerar las cachés habituales. Si falla, conservar estado y logs, verificar columnas y migraciones confirmadas debido al DDL de MySQL, y corregir hacia adelante o restaurar el punto verificado con sus fotos. No usar migrate:rollback para este módulo. Reconciliar escrituras posteriores si se requiere restaurar tras habilitar visitas.

Validación: 166 pruebas (1603 aserciones) pasaron en SQLite aislado para Equipment Review, Installation, Assign Invoice, lotes QuickBooks simulados, PDF, Distribution, Refill y navegación. Tras acortar el nombre del índice compuesto para respetar el límite de MySQL y cerrar la validación de identidad y defectos, se repitieron los cuatro casos de Equipment Review (50 aserciones). Queda pendiente validar MySQL/InnoDB y recepción de oficina. No hubo migraciones de producción.

### Correcciones finales de Equipment Reviews, PR #8

La retirada exige una confirmación explícita, motivo y serial de Stock válido del mismo modelo. Solo los hallazgos de contenido o condición física del THIA permiten registrar la sustitución. Zip ties, P-clamps y fijaciones se pueden corregir conservando el producto. La decisión queda en removal_confirmed_at junto al responsable y motivo. El reintento idéntico conserva el resultado y una segunda sustitución del mismo ítem se rechaza.

Los nuevos retiros mueven el serial a Field Return conservando el estado InProcess. El ítem conserva el momento de retirada y la recepción permanece pendiente mientras received_at sea nulo. Admin o Manager confirman el serial físicamente recibido. Solo entonces se registra usuario y fecha, se mueve a Review y se agrega la entrada de History. No se genera un rechazo de producción ni se inicia reciclaje o reparación. Los retiros previos del PR conservan sus datos y su ubicación. Una ubicación Review heredada no constituye confirmación de recepción.

El reemplazo conserva customer_id y equipment_id de la revisión y registra origin_installation_id sin añadir una instalación ficticia ni reescribir el cliente de la Installation original. La procedencia se propaga al sustituir un reemplazo. Installation muestra ambos mediante installedProductHistory. Equipment e Installed Products distinguen retirado de instalado; los snapshots nuevos omiten los retirados. History conserva los dos seriales y el ID de revisión. No se hace backfill de reemplazos previos sin origen confirmado; su vínculo original permanece consultable desde Equipment Reviews.

Despliegue por el propietario. Antes de la ventana, conservar el SHA anterior y ensayar la restauración en una copia MySQL/InnoDB de un respaldo consistente de la base y el almacenamiento privado. Confirmar que Stock, Review e Installed sean inequívocos y que la ubicación Field Return no esté duplicada. Con el servicio en mantenimiento, aplicar ambas migraciones pendientes en orden (Laravel omite la anterior si ya está registrada), comprobar su estado y regenerar cachés.

```sh
php artisan migrate --force --path=database/migrations/2026_12_03_100000_create_equipment_reviews.php --path=database/migrations/2026_12_03_110000_add_equipment_review_return_tracking.php
php artisan migrate:status
php artisan optimize
```

Si falla DDL o una validación, mantener mantenimiento, registrar el punto exacto y comprobar esquema, catálogo y registro migrations. Recuperar por corrección hacia adelante o restaurar el respaldo verificado y el código compatible si no hubo nuevas escrituras. Si ya hubo visitas o movimientos, reconciliar los cambios y fotos antes de restaurar. No utilizar migrate:rollback en estas migraciones.

Validación final de las correcciones: 167 pruebas aprobadas y 1649 aserciones en SQLite aislado. Incluye dos procesos compitiendo por reemplazar el mismo serial, mantenimiento de fijaciones, rechazo de sustitución sin confirmación o motivo, recepción manual, historial de Installation, Equipment y seriales, Invoice opcional y regresiones de Installation, Distribution, Refill y QuickBooks simulado. No hubo ejecución en MySQL/InnoDB aislado porque no hay una conexión configurada. Quedan pendientes ese ensayo y la validación de restauración antes de producción.


### Fase futura pendiente — QuickBooks Webhooks (Propuesta 3)

**Estado:** PENDIENTE, no iniciar hasta que el propietario lo solicite y la sincronización incremental CDC de Propuesta 2 esté estabilizada en producción.

**Objetivo:** Recibir webhooks autenticados de QuickBooks Online para detectar cambios en Customer, Item y Invoice casi en tiempo real y encolar la sincronización del registro correspondiente.

**Arquitectura prevista:** webhook verificado → evento persistido/deduplicado → Laravel Queue → motor compartido QboEngine (lecturas GET) → importación idempotente, auditoría y validaciones existentes. Reutilizar control de realm_id, bloqueos, reintentos y protección de Work Orders, Installations, Equipment Reviews, seriales e inventario. No escribir en QuickBooks.

**Respaldo obligatorio:** mantener CDC periódico y reconciliación completa para recuperar notificaciones perdidas, retrasadas o duplicadas. Incorporar seguridad del endpoint HTTPS, autenticidad de la firma, tratamiento de reentregas, control de tasa y observabilidad. Validar las especificaciones actuales de Intuit antes del desarrollo.

**Precondiciones para retomar:** cerrar pendientes operativos de Propuesta 2, comprobar respaldo externo y monitorización, revisar PR #9 e integridad del código desplegado. La futura propuesta 3 es una mejora sobre el motor existente, no una reescritura.
