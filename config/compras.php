<?php

/*
| Adquisiciones (docs/ADQUISICIONES_ETAPA2.md). D-33, adoptada provisionalmente y pendiente de ratificar: desde este
| total (en la moneda del presupuesto anual) la orden de compra debe adjudicarse a una cotización, con al menos el
| mínimo de cotizaciones vigentes. Valores fijos de configuración, sin variables de entorno.
*/
return [
    'umbral_cotizaciones' => '25000.00',
    'minimo_cotizaciones' => 3,
];
