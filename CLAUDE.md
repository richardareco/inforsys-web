## Detalles Técnicos del Stack (inforsys-web)
- **Framework:** Laravel 12 + PHP 8.2+
- **Panel Admin:** Filament 3 (Ruta principal: `/admin`)
- **Frontend Assets:** Vite 7 + Tailwind CSS 4
- **Herramientas de Desarrollo:** `composer run dev` (gestiona servidor, queue, logs y vite simultáneamente).

## Lógica de Negocio
- **Entidades Core:** Usuario, Empresa, Cliente, Ítem.
- **Dashboard:** Implementado con widgets de Filament (Estadísticas, Gráficos de Ventas, Rankings).
- **Regla de Oro:** Siempre usar los Recursos de Filament (Resources) para los CRUDs y Widgets para las métricas, manteniendo la compatibilidad con las bases de datos externas de los clientes.

## Módulos Existentes
| Módulo | Tipo | Tabla Delphi | Estado |
|--------|------|--------------|--------|
| POS / Punto de Venta | Filament Page (Livewire) | invo1, invo2, cajareg, items, itemsdepo | ✅ Completo |
| Dashboard Analytics | Widgets Filament | invo1, gastos, dev_cliente1, cuentas_acobrar | ✅ Completo |
| Clientes | Resource | cliente (+ departamentos, distritos, ciudad) | ✅ Completo |
| Proveedores | Resource (grupo Compras) | proveedor | ✅ Completo |
| Facturación electrónica | POS + Resource + comando | timbrado, invo1, factura1 (+ factura_config, facturas_electronicas locales) | ✅ Completo |
| Productos / Ítems | Resource | items, itemsdepo, deposito, proveedor, itemsimage, items_ficha (opcional) | ✅ Completo |
| Usuarios | Resource | users (local) | ✅ Completo |
| Empresas | Resource (superadmin) | empresas (local) | ✅ Completo |
| Pedidos de la tienda | Resource | tienda_pedidos (local) → invo1, invo2, cajareg al generar la venta | ✅ Completo |

### Tablas Delphi creadas para la web
- `items_ficha` (ficha comercial: marca, contenido, descripcion, beneficios, modo_uso, ingredientes, tipo_piel, tonos JSON, advertencias, destacado, mod_fecha; `item` único = `items.item`). La creamos para la web, también se puede completar desde Delphi y **su existencia es opcional por base**: verificar siempre con `FichaProducto::tablaExiste()` y, si falta, caer en `items.descr1`. Es latin1 (el modelo `ItemFicha` limpia lo que no entra en latin1). No se usa `itemsobs` (son observaciones internas de compra). La ficha nunca expone costos.

- `producto_info_extra` (tabla **local** de la web, por empresa): secciones de información extra con título y contenido libres que cada empresa agrega a la ficha de un producto (formato igual a los tonos). Se carga en Productos → pestaña "Información del producto" y se muestra en el modal del POS de catálogo. No toca la base Delphi.

### Dashboard del vendedor
- Un usuario con rol `vendedor` ve en el Dashboard solo sus propias ventas (`invo1.pernr` = su `users.personal_id`): total, ventas, ticket, unidades, ventas por día, por categoría, productos más vendidos y su meta; filtrable por mes o rango. Los widgets están en `app/Filament/Widgets/Vendedor/` y los datos en `Services/Dashboard/VentasVendedor`. Nunca muestra datos de la empresa ni de otros vendedores (ni el PDF del dashboard). Las metas pueden ser de la empresa (`metas.personal_id = ''`) o de un vendedor (`personal_id` = `personal.pernr`).

- Dashboard administrativo: tiene la pestaña **Metas por vendedor** (filtro "General / Metas por vendedor" y selector de mes): meta de la empresa y avance de cada vendedor con meta (servicio `Services/Dashboard/MetasVendedores`; estado Cumplida / Al día / Atrasada según el ritmo esperado del mes). En Metas de Ventas el tipo de meta es "De la empresa" o "Por vendedor".

- Tienda online (módulo `ecommerce`): administradores y superadministradores configuran la tienda; el rol vendedor solo ve la tarjeta del enlace (**Copiar link** y **Abrir tienda**) para enviárselo a un cliente, sin formulario y sin poder guardar (`TiendaOnlinePage::puedeConfigurar()`).

### Caja → Cobros (módulo `cobros`)
- Pantalla del cajero (`CobrosPage`, servicio `Services/Caja/CobrosPendientes`): lista las ventas pendientes de cobro (flag 4, sin `cajanr`, sin crédito) que dejó el POS de empresas con el módulo de caja apagado, y las cobra con efectivo / transferencia / tarjeta (o mezcladas), insertando `cajareg` y enlazando `invo1.cajanr` igual que el POS. El cajero entra directo a esta pantalla. Se mantiene al día consultando cada 2 s una huella liviana (`GET /caja/cobros/firma`, `CobrosFirmaController`) y recargando el listado solo si cambió; avisa con sonido cuando entra una venta nueva. El cobro bloquea la fila de la venta para que dos cajeros no la cobren dos veces.

- Caja → **Consulta de cobros** (`ConsultaCobrosPage`, `Services/Caja/CobrosRealizados`, mismo módulo `cobros`): cobros ya registrados en `cajareg` enlazados a su venta (también los del POS con caja), con resumen por forma de pago, búsqueda, período y botón **Reimprimir** (ticket de la venta con la forma de pago real; si fue mixto lo detalla).

### Tienda online → pedidos (módulo `pedidos_tienda`)
- En Tienda online el administrador elige qué hace el carrito (`ecom_config.modo_carrito`): **whatsapp** (arma el mensaje, como siempre; sin número no hay carrito) o **pedido** (el cliente deja sus datos y el pedido queda registrado; no necesita WhatsApp).
- El pedido vive en tablas **locales** (`tienda_pedidos`, `tienda_pedido_items`), con precios del sistema (nunca los del navegador) y código `WEB-00001` por empresa. **No toca Delphi ni el stock.** El cliente ve su pedido en `/tienda/{slug}/pedido/{token}`.
- Ventas → **Pedidos de la tienda** (`TiendaPedidoResource`, servicio `Services/Tienda/PedidosTienda`): el vendedor revisa y toca **Generar venta**. Con módulo de caja se cobra en el momento (elige efectivo/transferencia/tarjeta); sin módulo la venta queda pendiente de cobro (flag 4 sin `cajanr`) y la cajera la cobra en Caja → Cobros. En ambos casos recién ahí se descuenta el stock.
- La venta en Delphi la arma `Services/Ventas/VentaDelphi` (compartido con los pedidos de WhatsApp).

### Compras (módulo `compras`, grupo de menú Compras)
- **Nueva compra** (`NuevaCompraPage`) y **Compras realizadas** (`CompraResource`, detalle y anular); lógica en `Services/Compras/RegistroCompra`. Tablas Delphi `compra1` / `compra2`.
- Los **triggers** hacen el trabajo: `compra1` genera `compnr`; `compra2` al insertar suma stock (items, itemsdepo, itemsmov, `stk_contable` solo con comprobante) y **pisa en items** costo, precios 1-6, IVA, descripción, unidad, etc. con lo que trae el renglón → la web copia en cada renglón los datos actuales del producto y solo cambia cantidad, costo y precios 1-3.
- Contado: `tipo_compra='1'`, saldo 0; efectivo (`forma_pago='1'`) → egreso en `caja_central_movimientos` (MyISAM: no entra en rollback); transferencia (`'2'`) → `banco_mov` tipo S (trigger descuenta `banco_cuenta.saldo`). Crédito: `tipo_compra='2'`, saldo = total, `fecha_vncto`.
- La web **no toca `proveedor.deuda`** al guardar (decisión del dueño). Las compras web llevan `pc_id='WB'`; al anularlas se compensa la resta que hace el trigger de `compra1`. Al anular una transferencia se devuelve a mano el saldo de la cuenta (el trigger borra `banco_mov` sin devolverlo). No se anula un crédito con pagos.
- "Nuevo producto" en la compra crea el item (stock 0, código = último numérico + 1 con 7 dígitos) y lo agrega.

### Clientes y proveedores
- `ClienteResource` / `ProveedorResource` guardan con `Services/Terceros/RegistroCliente` / `RegistroProveedor` (nunca con el modelo directo). Módulos `clientes` y `proveedores`.
- RUC de Paraguay: `App\Support\Ruc` (DV módulo 11, se guarda `base-dv`). `Services/Terceros/Documento` traduce tipo + número a las columnas de Delphi: RUC → `contribuyente=1`, `ruc_dv`, `tipo_contribuyente` (2 si es jurídica); cédula/pasaporte → `ruc = identidad = número`, `contribuyente=0`, `tipo_documento` SIFEN (1/2/3, 5 sin documento). La factura electrónica (Delphi) lee `contribuyente`, `identidad`, `departamento`, `distrito`, `cod_ciudad`, `numero_casa`.
- No se repite un documento (busca con y sin DV); al editar solo se controla si cambió (hay duplicados viejos en las bases). Código nuevo = `nro` siguiente con 4 dígitos (clientes) o 3 (proveedores), saltando los usados — lo usan también el POS y `VentaDelphi`.
- No se borra con ventas/compras/pagos/saldo (o el cliente OCASIONAL): se desactiva (`activo=0`).
- Consulta del RUC a turuc.com.py (`Services/Terceros/ConsultaRuc`): solo si la empresa activó `empresas.consulta_ruc` (Configuraciones → Clientes); URL fija, 40 consultas/hora por usuario, un fallo nunca bloquea.
- En Nueva compra el selector de proveedor permite crear uno nuevo (`ProveedorResource::campos()`).

### Facturación electrónica (API propia: proyecto `C:\proyectos\Inforsys_factura`, https://factura.inforsyspdv.com/api/<empresa>)
- Configuraciones → **Facturación electrónica** (`factura_config`, local, por empresa): empresa en la API, API key (cifrada), establecimiento, punto, formato del KuDE, botón Probar conexión. Contrato: `docs/api-referencia.md` de ese proyecto (validación estricta: no mandar campos de más).
- POS (los tres tipos): selector **Ticket / Factura** (`partials/pos-comprobante`); con cliente con RUC válido pasa solo a Factura, a mano se respeta hasta cambiar de cliente. Factura exige RUC válido (con guion; sin guion solo si `ruc_dv` está aparte) y productos con IVA 5/10 (la API no admite exentas); se valida en el servidor antes de guardar la venta.
- `Services/Facturacion/EmisionFactura`: numeración en la tabla Delphi **`timbrado`** (fila `nro_sucursal` = establecimiento, `nro_expedicion` = punto; `secuencia_actual` = PRÓXIMO número), saltea números ya usados (invo1.nro_factura / DOCUMENT_EXISTS de la API). Al enviarse deja invo1 como Delphi (nro_factura, cdc, estado_fac=1, imp_factura=1, grabada5/10, fecha_fac) + fila en `factura1`. 422 → ERROR y libera el número; sin respuesta → SIN_CONFIRMAR y se reenvía el MISMO JSON (idempotente).
- `facturas_electronicas` (local) guarda cada envío; Ventas → **Facturas electrónicas** (módulo `facturacion`): estado, PDF (`/factura-electronica/{id}/kude`, el servidor lo pide a la API), reintentar, consultar estado.
- Comando `facturas:estado` (scheduler cada minuto; en el VPS hace falta el cron `* * * * * php artisan schedule:run`): consulta `/de/estado` y deja invo1.estado_fac = 2 al aprobarse.
- Decisión del dueño: la factura va siempre como **contado en efectivo** (aunque se cobre con tarjeta o transferencia), **solo productos gravados** (5/10, sin exentas) y **sin anulación** desde la web por ahora.
- El alta de cliente del POS (`partials/pos-cliente-ruc`) valida el RUC, avisa si ya existe y consulta la SET si la empresa lo activó.

### Venta por metro / cantidad y precio (`empresas.venta_por_medida`)
- Configuraciones → Ventas → «Pedir cantidad y precio (venta por metro)». No es un tipo de POS: funciona en los tres (`partials/pos-medida`, bottom sheet en celular, centrada en PC). Cada producto abre la ventana de cantidad y precio (`PosPage::abrirMedida` / `confirmarMedida`; precio mínimo por usuario y stock validados en el servidor).
- Unidad `Metro` (`PosPage::esMetro`, `items.unit`): se cargan m², se vende por **caja cerrada** con `items.pack` = m² por caja (sin pack no se vende). En invo2 va en **metros** (qty = cajas × pack, precio por m²), igual que el stock. Productos → «Unidad de venta» carga unit y pack.

### Presupuestos (módulo `presupuestos`, tablas Delphi `presupuesto1` / `presupuesto2`)
- Ventas → **Presupuestos** (`PresupuestoResource`: lista, detalle, Editar, Anular, Pasar a ventas, PDF, WhatsApp). Crear y editar: `PresupuestoCrearPage` (`?editar=presnr`), pensada para celular (barra fija con total y Guardar) y PC (dos columnas). Lógica en `Services/Ventas/RegistroPresupuesto` (transacción, precio mínimo del usuario, `pc_id='WB'`).
- El trigger de `presupuesto1` genera `presnr`; al poner `anulado=1` el trigger anula los renglones. Estado: activo / vendido (`cerrado=1`) / anulado. Solo un activo se edita (se reemplazan los renglones), se anula o se pasa a ventas. Un usuario con `personal_id` presupuesta a su nombre y el rol vendedor solo ve los suyos.
- Cantidad y precio con la misma ventana del POS (trait `Filament/Concerns/CantidadYPrecio`, partial `pos-medida`); no bloquea por stock. Con venta por metro, las líneas Metro van en metros con `presupuesto2.pack`.
- **Pasar a ventas**: abre el POS con `?presupuesto=presnr` (`PosPage::cargarPresupuesto`, revalida stock y precio); al cobrar, dentro de la transacción de la venta queda `cerrado=1`. No hay columna de enlace en `invo1`.
- **Compartir PDF**: ver sección «Compartir PDF».
- Validez: `empresas.presupuesto_validez` (Configuraciones → Ventas, 15 días por defecto) → «Válido hasta» en el PDF y en WhatsApp. El WhatsApp manda el detalle en texto (el PDF pide iniciar sesión) al celular en formato 595….

### Compartir PDF (ventas, facturas electrónicas, presupuestos)
- Acción común `App\Support\CompartirPdf::accion()` (lista y detalle): el clic corre en el navegador (`alpineClickHandler` → `window.compartirPdf`, script global `filament/components/compartir-pdf-script` en HEAD_END) porque el navegador solo comparte en el mismo toque. En el celular abre el menú de compartir con el PDF adjunto (WhatsApp, correo); en una PC sin esa función descarga el PDF y abre WhatsApp (wa.me con el celular del cliente en formato 595…).
- Los detalles precargan el PDF (`filament/components/precargar-pdf`); si tarda y el navegador ya no deja compartir, el segundo toque es inmediato.
- PDFs: venta `/comprobante/{invnr}/pdf` (tipo ticket de 80 mm con alto según renglones, cliente `custname`/`addr`, vendedor de `personal`, forma de pago de `cajareg`); factura el KuDE de la API (`factura.kude`); presupuesto `presupuesto.pdf`.

### Tipos de punto de venta (`empresas.tipo`)
- `general` → `pos-page`, `supermercado` → `pos-page-minimal`, `catalogo` → `pos-page-catalogo` (Catálogo / Boutique: grilla con fotos y ficha del producto). Lista en `PosPage::TIPOS`; el administrador de cada empresa lo elige en Configuraciones → Ventas. Cada tipo tiene su propia vista y comparte la lógica de `PosPage`; un cambio en un tipo no debe tocar a los demás.
- Búsqueda de productos: `App\Support\BusquedaProductos::aplicar()` la comparten Ventas (POS) y el listado de Productos: cada palabra en código, referencia, código de barras o descripción, en cualquier parte y en cualquier orden. Un cambio en la búsqueda va ahí, no en cada pantalla.
- Lector de código de barras con la cámara: Ventas tiene el suyo (Alpine en `pos-page`); para formularios hay uno global `window.leerCodigoBarras()` / `window.leerCodigoEnCampo($el)` (`filament/components/lector-codigo-script`, HEAD_END), usado en Productos → Código de Barra (`suffixAction` con `alpineClickHandler`).

## Roadmap de Módulos (prioridad según impacto para clientes)

### Alta Prioridad
- **Historial de Ventas / Facturas** — Listado de `invo1` con filtros, detalle de ítems (`invo2`), reimprimir comprobante. Complemento natural del POS.
- **Cierre de Caja** — Resumen diario de `cajareg` (efectivo, transferencia, tarjeta), comparación vs ventas, botón cerrar caja.
- **Cuentas por Cobrar** — Tabla `cuentas_acobrar`, deudas por cliente, vencimientos, marcar pagos.

### Media Prioridad
- ~~Proveedores~~ — hecho (ver Clientes y proveedores).
- ~~Compras~~ — hecho (ver sección Compras).
- **Gastos** — Registro de `gastos` directamente desde la app.

### Utilidades
- **Reportes PDF / Excel** — Ventas por período/vendedor/producto. Exportar con logo de la empresa (`barryvdh/laravel-dompdf` + `filament-excel`).
- **Personal / Vendedores** — Gestión de tabla `personal` (ya usada en widget de vendedores).

## Dashboard — Mejoras Planificadas
- **Exportar a PDF** con logo de la empresa del usuario autenticado (usando `barryvdh/laravel-dompdf`)
- **Gráfico adicional:** comparativo por categoría de producto o por método de pago (efectivo vs tarjeta vs transferencia)
- Las tarjetas de estadísticas son correctas, mantener el diseño actual
- PDF debe incluir: logo empresa, nombre empresa, período seleccionado, todas las tarjetas KPI, todos los gráficos, fecha de generación
