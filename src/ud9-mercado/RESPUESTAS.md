# Respuestas · UD9 Mercado del Gremio

## Paso 3 · Modos de fetch

1. **Con `FETCH_NUM`, ¿qué índice tiene la primera columna? ¿El temario dice `$row[1]`?**
   La primera columna tiene el índice **0** (`$row[0]`), la segunda es `$row[1]`, etc.
   Por tanto, lo que dice el temario (`$row[1]` para la primera columna) **no es correcto**:
   con `FETCH_NUM` los índices empiezan en 0.

2. **¿Qué modo usarías para rellenar un `<select>` con id y nombre?**
   Usaría **`PDO::FETCH_KEY_PAIR`**: devuelve directamente un array asociativo
   `id => nombre`, ideal para recorrerlo y crear las `<option>`. (Si necesitara más
   columnas por fila, usaría `FETCH_ASSOC`).

## Paso 5 · Inyección SQL y login seguro

**¿Por qué entra el login inseguro?**

El login inseguro concatena los datos del usuario directamente dentro del SQL:

```php
$sql = "SELECT id, usuario FROM legado_usuarios
         WHERE usuario = '$usuario' AND password = '$clave'";
```

- Con usuario `admin' -- ` y cualquier contraseña, la consulta que llega a MySQL es:

  ```sql
  SELECT id, usuario FROM legado_usuarios
   WHERE usuario = 'admin' -- ' AND password = 'loquesea'
  ```

  El `-- ` es un comentario en SQL: anula toda la parte de la contraseña. La consulta
  queda como `WHERE usuario = 'admin'` y devuelve al administrador sin conocer su clave.

- Con contraseña `' OR '1'='1`, la condición final queda
  `... AND password = '' OR '1'='1'`, que siempre es verdadera; MySQL devuelve la
  primera fila de la tabla (el primer usuario) aunque no se sepa la contraseña.

En resumen, el texto tecleado se interpreta como **código SQL** en lugar de como un
dato. El login seguro lo evita enviando los valores como parámetros de una sentencia
preparada (`WHERE usuario = ?`) y comprobando la clave con `password_verify()` contra
el hash guardado.

## Paso 6 · Compra sin transacción con fallo simulado

En la demo 3 (**Simular fallo** + **SIN transacción**), el método `comprar()` ejecuta
primero el `UPDATE` que resta el oro del aventurero. Al no haber `beginTransaction()`,
MySQL trabaja en modo **autocommit**: ese cambio se guarda inmediatamente. Después se
lanza la excepción `Fallo simulado tras cobrar` antes de restar el stock, añadir el
objeto al zurrón y registrar la compra. Como no hay transacción abierta, no se puede
hacer `ROLLBACK`: el aventurero pierde el oro y no recibe nada. Es exactamente el
problema que resuelve la versión con transacción, donde el `rollBack()` deshace también
la resta de oro.

## Capturas

- Paso 1 · Conexión PDO con 15 objetos y 6 aventureros:

  ![Paso 1](capturas/01_conexion.png)

- Paso 2 · Filtro tipo Poción, precio máximo 100 y orden por precio descendente:

  ![Paso 2](capturas/02_catalogo.png)

- Paso 4 · Catálogo con alta, edición y borrado:

  ![Paso 4](capturas/04_objetos.png)

- Paso 5 · Login seguro como `elira` / `gremio123`:

  ![Paso 5](capturas/05_login.png)

- Paso 6 · Compra normal dentro de una transacción (oro 850 → 825, stock 40 → 39):

  ![Paso 6](capturas/06_comprar.png)

- Paso 7 · Importación de `catalogo_nuevo.csv` (3 nuevos y 2 actualizados):

  ![Paso 7](capturas/07_csv.png)

## Qué me ha costado más y cómo lo he resuelto

Lo que más me costó fue la compra con transacción: había que leer antes de escribir con
`FOR UPDATE`, comprobar stock y oro con mensajes claros, hacer las cuatro escrituras en
el orden correcto y asegurarse de que, si falla la simulación, el `rollBack()` se ejecuta
y además la excepción se vuelve a lanzar (`throw $ex;`) para que la página muestre el error
en vez de decir que la compra se realizó. Lo resolví siguiendo los pasos a)–i) del TODO,
añadiendo la traza en cada paso y probando los tres casos: compra normal, fallo con
transacción (el oro no cambia) y fallo sin transacción (el oro se pierde).

Otro punto delicado fue la importación CSV: quitar el BOM de la cabecera, respetar el
formato con `;` y comillas, validar cada fila con `ObjetoModelo::validar()` y dejar todo
en una única transacción para que un error en la línea 3 o 4 haga `ROLLBACK` de todo el
fichero. Se comprobó con `catalogo_con_error.csv` (errores en líneas 3 y 4, nada
importado) y `catalogo_nuevo.csv` (3 insertados y 2 actualizados, Poción de curación a 22).

## Nota sobre el uso de IA

Se ha utilizado apoyo puntual de IA para consultar dudas concretas durante la práctica
y revisar la redacción de este documento.
