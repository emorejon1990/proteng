# Products History

## Consulta

En Settings → Products History, View abre un modal de solo lectura para el número de serie de la fila. La consulta usa el products_id del registro seleccionado, incluso si el listado está filtrado. Recupera el historial en una sola consulta ordenada por date e id ascendentes. Cada evento ocupa una viñeta y conserva el texto completo, los saltos de línea y la fecha en formato día/mes/año. Blade escapa el contenido. El límite de 50 caracteres sigue aplicándose únicamente a la tabla.

Los eventos vacíos muestran “No description provided.” Si todos están vacíos, se indica además que el producto no tiene descripciones. El contenido se desplaza dentro del modal y se cierra con el botón nativo de Filament.

## Autorización

| Acción | Admin | Manager sin Admin |
|---|---|---|
| Listado y View | Sí | Sí |
| Crear manualmente | No | No |
| Editar descripción | Sí | No |
| Eliminar una fila con confirmación | Sí | No |
| Eliminar la selección con confirmación | Sí | No |

HistoryPolicy aplica viewAny, view, update, delete y deleteAny. Filament utiliza estas decisiones al mostrar y ejecutar las acciones. Antes de cada escritura se vuelve a comprobar la autorización en servidor. La selección masiva afecta solo a los eventos seleccionados. No hay ruta independiente de edición registrada. La edición se limita a la descripción porque el esquema anterior estaba comentado y cambiar las referencias podría alterar la trazabilidad. Los procesos que registran movimientos automáticamente conservan su comportamiento.

El listado no ofrece Create y el recurso no registra una ruta de alta. HistoryResource::canCreate() y HistoryPolicy::create() deniegan la creación manual para cualquier rol. La página CreateHistory devuelve HTTP 403 si se intenta abrir directamente mediante Livewire. Los servicios internos pueden seguir usando History::create() y logHistory() sin pasar por las acciones de Filament.

## Validación local del 29 de diciembre de 2026

Se usó SQLite en memoria con datos simulados y APP_CONFIG_CACHE apuntando a una ruta de pruebas sin caché previa. No ejecutar con la configuración cacheada del entorno habitual.

- ProductHistoryResourceTest pasó 11 casos y 122 aserciones. Se comprobó la ausencia de acción y ruta, el rechazo del acceso directo y de solicitudes manipuladas, y la escritura automática. También se validaron el modal, el orden de los eventos, el aislamiento entre productos y los permisos de edición y eliminación individual y masiva.
- Pasaron 158 pruebas de regresión de producción, reparaciones, instalaciones, distribución e inventario, incluidas las reservas de seriales y la disponibilidad de Stock. La ejecución conjunta pasó 169 pruebas con 1598 aserciones. Después se repitieron las 11 específicas con la comprobación adicional del 403 en ambos paneles.
- Pint y git diff --check pasaron. Pendiente la revisión visual por el propietario en su entorno local, especialmente con historiales largos.
