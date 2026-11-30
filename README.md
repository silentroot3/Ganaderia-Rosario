<div align="center">

<img src="assets/img/logo-horizontal.png" alt="Ganadería El Rosario" width="420">

# Sistema de Gestión Ganadera · El Rosario

**Control integral de un corral de engorda: desde que llega el ganado hasta que se vende.**

Recepción · Clasificación · Corrales · Alimentación · Sanidad · Costos · Ventas · Trazabilidad

<br>

![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?style=for-the-badge&logo=php&logoColor=white)
![MariaDB](https://img.shields.io/badge/MariaDB-MySQL-003545?style=for-the-badge&logo=mariadb&logoColor=white)
![Apache](https://img.shields.io/badge/Apache-mod__rewrite-D22128?style=for-the-badge&logo=apache&logoColor=white)
![Bootstrap](https://img.shields.io/badge/Bootstrap-5.3-7952B3?style=for-the-badge&logo=bootstrap&logoColor=white)
![Font Awesome](https://img.shields.io/badge/Font_Awesome-6.4-528DD7?style=for-the-badge&logo=fontawesome&logoColor=white)

![Estado](https://img.shields.io/badge/estado-en%20desarrollo-2ea44f?style=flat-square)
![Idioma](https://img.shields.io/badge/idioma-español-blue?style=flat-square)
![Autor](https://img.shields.io/badge/autor-silentroot3-181717?style=flat-square&logo=github)

</div>

---

## 📑 Contenido

- [Acerca del proyecto](#-acerca-del-proyecto)
- [Módulos](#-módulos)
- [Roles y permisos](#-roles-y-permisos)
- [Flujo del ganado](#-flujo-del-ganado)
- [Tecnologías](#-tecnologías)
- [Instalación](#-instalación)
- [Estructura del proyecto](#-estructura-del-proyecto)
- [Cálculo de costos](#-cálculo-de-costos-por-animal)
- [Seguridad](#-seguridad)
- [Documentación](#-documentación)
- [Autor](#-autor)

---

## 🐄 Acerca del proyecto

**Ganadería El Rosario** es un sistema web para administrar un corral de engorda de bovinos. Cada animal se registra con su **arete de 12 dígitos**, y el sistema sigue su historia completa: compra, recepción, pesajes, corral, alimentación, tratamientos, costos y venta.

Cada usuario ve **solo los módulos de su rol** (recepcionista, clasificador, alimentador, veterinario o administrador). El sistema genera **alertas automáticas** cuando algo requiere atención: stock bajo, animales en retiro, compras por recibir o solicitudes pendientes.

### ✨ Características principales

| | |
|---|---|
| 🏷️ **Trazabilidad por arete** | Hoja de vida de cada animal, imprimible o exportable a PDF |
| ⚖️ **Pesajes y GDP** | Ganancia diaria de peso por animal y por corral, con historial de repesajes |
| 🏠 **Asignación de corrales** | Sugiere el corral según sexo, peso y edad, y respeta el cupo |
| 🍽️ **Alimentación por receta** | Dietas por etapa; cada comida descuenta los ingredientes de la bodega |
| 🩺 **Sanidad** | Tratamientos, agenda, dosis por peso y bloqueo de venta durante el retiro |
| 💰 **Costos reales** | Compra + alimentación + medicina + otros, por animal y por kilo |
| 🛒 **Ventas** | Catálogo, carrito, autorización, guía y hoja de venta con ganancia por animal |
| 📊 **Reportes** | Ventas y rentabilidad por rango de fechas, exportables a Excel (CSV) y PDF |
| 🔔 **Alertas** | Stock bajo, retiros, compras por recibir, solicitudes y animales de menos de 100 kg |
| 💾 **Respaldo** | Descarga de un `.sql` completo desde el panel de configuración |

---

## 🧩 Módulos

| Módulo | Ruta | Descripción |
|---|---|---|
| 📈 Dashboard | `/dashboard` | Resumen general y accesos rápidos |
| 🚚 Recepción | `/recepcion` | Recibir compras de ganado: llegó bien, enfermo, muerto o no llegó |
| 🐂 Bovinos | `/bovinos` | Inventario de animales y registro de bajas |
| ⚖️ Clasificación | `/clasificacion` | Pesaje, asignación a corral, repesajes, clasificación por edad y reacomodo |
| 🏠 Corrales | `/corrales` | Alta, edición, cupo, migración de animales entre corrales |
| 🌾 Alimentación | `/alimentacion` | Dietas, mezclas, inventario, entradas, reparto y control por corral |
| 🩺 Sanidad | `/sanidad` | Hospital, atención, altas, historial, dosis y agenda veterinaria |
| 💊 Tratamientos | `/tratamientos` | Animales en retiro e inventario de medicamentos |
| 📉 Seguimiento | `/seguimiento` | Registro de pesajes y ganancia diaria de peso |
| 💵 Costos | `/costos` | Costo por animal y gastos manuales |
| 🛍️ Compras | `/compras` | Compras de ganado, alimento y medicamento |
| 🤝 Proveedores | `/proveedores` | Catálogo de proveedores con UPP |
| 📝 Solicitudes | `/solicitudes` | Pedidos internos (veterinario y alimentador → administrador) |
| 🛒 Ventas | `/ventas` | Catálogo, carrito, precios, descuentos, autorización, guía y hoja de venta |
| 📊 Reportes | `/reportes` | Rentabilidad y ventas con exportación |
| 🔎 Trazabilidad | `/trazabilidad` | Hoja de vida completa por arete |
| 🔔 Alertas | `/alertas` | Centro de avisos pendientes y atendidos |
| 👥 Usuarios | `/usuarios` | Alta, edición, activar o desactivar y restablecer contraseña |
| ⚙️ Configuración | `/configuracion` | Datos del rancho, IVA, límites de alertas y respaldo |

---

## 👥 Roles y permisos

| Rol | Qué hace en el sistema |
|---|---|
| 🚚 **Recepcionista** | Recibe las compras, captura peso real y arete, y reporta animales enfermos o muertos |
| ⚖️ **Clasificador** | Pesa, clasifica y asigna corrales; registra pesajes de seguimiento |
| 🍽️ **Alimentador** | Registra comidas por corral, administra dietas e inventario de alimento |
| 🩺 **Veterinario** | Atiende animales en hospital, aplica tratamientos y da altas |
| 🧑‍💼 **Administrador** | Compras, ventas, costos, reportes, usuarios y configuración |

El menú lateral se arma según los permisos de cada rol (`includes/permisos.php`).

---

## 🔄 Flujo del ganado

```mermaid
flowchart LR
    A[🛍️ Compra] --> B[🚚 Recepción]
    B -->|Sano| C[⚖️ Clasificación]
    B -->|Enfermo| H[🩺 Hospital]
    H -->|Alta| C
    C --> D[🏠 Corral]
    D --> E[🌾 Alimentación]
    D --> F[📉 Seguimiento / Pesajes]
    D -.->|Anomalía| H
    E --> G[🛒 Venta]
    F --> G
    G --> R[📊 Reportes y costos]
```

---

## 🛠️ Tecnologías

| Capa | Herramienta |
|---|---|
| Backend | PHP 8 con PDO |
| Base de datos | MariaDB / MySQL |
| Servidor | Apache con `mod_rewrite` (URLs limpias en `.htaccess`) |
| Interfaz | Bootstrap 5.3, Font Awesome 6.4, CSS propio |
| Exportación | CSV (Excel) y PDF por impresión del navegador, sin librerías externas |

---

## 🚀 Instalación

### Requisitos

- PHP 8.0 o superior con la extensión `pdo_mysql`
- MariaDB 10.x o MySQL 8.x
- Apache 2.4 con `mod_rewrite` y `AllowOverride All`

### Pasos

**1. Clona el repositorio**

```bash
git clone https://github.com/silentroot3/Ganaderia-Rosario.git
cd Ganaderia-Rosario
```

**2. Crea la configuración** a partir de la plantilla y escribe tus datos de base de datos, `BASE_URL` y `SALT`:

```bash
cp includes/config.example.php includes/config.php
```

**3. Crea la base de datos y carga la estructura**

```bash
mariadb -u usuario -p -e "CREATE DATABASE Ganaderia_Rosario CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mariadb -u usuario -p Ganaderia_Rosario < bd_estructura_actual.sql
```

Después aplica las migraciones de la carpeta `database/` (`migracion_final.sql` y los scripts `sprintN_*.sql` en orden). Los archivos `datos_prueba.sql` y `seed_*.php` son opcionales y cargan datos de ejemplo.

**4. Configura Apache** con un VirtualHost que apunte a la carpeta del proyecto:

```apache
<VirtualHost *:80>
    ServerName ganaderia.local
    DocumentRoot /var/www/ganaderia/desarrollo_software
    <Directory /var/www/ganaderia/desarrollo_software>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

```bash
sudo a2enmod rewrite && sudo systemctl restart apache2
```

**5. Da permisos de escritura** a la carpeta de archivos subidos:

```bash
sudo chown -R www-data:www-data uploads/
```

**6. Abre** `http://ganaderia.local/login` en el navegador.

---

## 📁 Estructura del proyecto

```
Ganaderia-Rosario/
├── assets/
│   ├── css/            # Estilos del panel y del login
│   ├── img/            # Logo, favicon e íconos
│   └── js/             # Scripts (cálculo de dosis por peso)
├── database/           # Migraciones SQL y datos de prueba por sprint
├── docs/               # Manual de usuario y guías de prueba
├── includes/           # Núcleo: configuración, BD, seguridad, permisos y librerías de negocio
├── modules/            # Un directorio por módulo (recepción, ventas, sanidad…)
├── uploads/            # Archivos subidos (no se versionan)
├── .htaccess           # URLs limpias y bloqueo de rutas internas
└── index.php           # Punto de entrada
```

---

## 💰 Cálculo de costos por animal

```
Costo total = Compra + Alimentación + Medicina + Otros
```

| Concepto | Cómo se calcula |
|---|---|
| **Compra** | Precio por kg × peso de entrada (o precio total ÷ cantidad) |
| **Alimentación** | Cada comida (kg × costo/kg de la dieta) se reparte entre los animales que estaban en ese corral ese día |
| **Medicina** | Dosis × precio unitario del inventario (promedio ponderado) |
| **Otros** | Gastos manuales asignados a un animal, a un corral o generales |

---

## 🔐 Seguridad

- Contraseñas con hash y bloqueo tras **3 intentos fallidos** durante 15 minutos
- Sesión única por usuario con expiración por inactividad
- Tokens **CSRF** en las acciones que modifican datos
- Permisos por rol en cada módulo
- `.htaccess` bloquea el acceso directo a `includes/`, `.git`, `.sql` y respaldos
- Las credenciales reales viven en `includes/config.php`, que está en `.gitignore`

> ⚠️ En producción desactiva `display_errors` y activa `session.cookie_secure` si usas HTTPS.

---

## 📚 Documentación

- 📖 [Manual de usuario](docs/MANUAL_USUARIO.md): guía paso a paso por rol
- 🧪 [Guía de pruebas HU-019](docs/PRUEBAS_HU019.md)
- 📦 [Notas de entrega](README_ENTREGA.md)

---

## 👤 Autor

<div align="center">

**silentroot3**

[![GitHub](https://img.shields.io/badge/GitHub-silentroot3-181717?style=for-the-badge&logo=github)](https://github.com/silentroot3)

<br>

<sub>Ganadería El Rosario · Sistema de Gestión Ganadera</sub>

</div>
