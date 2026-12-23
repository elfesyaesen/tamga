# Tamga: PHP ile Excel (XLSX) okuma ve yazma

**PHP'de verileri Excel'e aktarmak ve `.xlsx` dosyalarını içe aktarmak için hızlı, hafif kütüphane: düşük bellekle çalışan, bağımlılıksız, akışlı XLSX yazıcı ve okuyucu.**

Tamga, PHP verilerini Excel'e aktarır: herhangi bir iterable'ı (dizi, generator, veritabanı imleci) düzgün bir `.xlsx` çalışma kitabına dönüştürür. Satırlar yazıldıkça diske akar; bu yüzden yüz satır da yazsanız bir milyon satır da, bellek kullanımı sabit kalır. `.xlsx` dosyalarını da aynı şekilde okur: satır satır, gerçek PHP değerleri olarak.

> *Tamga*: Eski Türk boylarının kendilerine ait olana vurduğu mühür.

[English](README.md)

Tek ihtiyacınız büyük Excel dosyalarını hızlıca yazmak ya da okumaksa, PhpSpreadsheet'e hafif bir alternatif.

## Özellikler

- **Hızlı.** 100.000 satır × 10 sütun yaklaşık bir saniyede yazılır. Ölçümlerimizde bu, yaygın PHP tablo kütüphanelerinden 2–10 kat daha hızlı.
- **Okurken de hızlı.** 100.000 satır × 10 sütun yaklaşık yarım saniyede okunur.
- **Sabit bellek.** Yazarken 10.000 satırda da 1.000.000 satırda da en fazla yaklaşık 6 MB bellek kullanır. Okurken de bellek sınırlıdır; bkz. [Okumak](#php-ile-excel-dosyası-okumak).
- **Gerçek tipler.** Sayılar, tarihler ve mantıksal değerler Excel'de gerçek değer olarak yazılır; doğru sıralanır, süzülür ve toplanır.
- **Varsayılan olarak güvenli.** Metin asla formül olarak çalışmaz, uzun kimlik numaraları yuvarlanmaz; Tamga'nın yazamayacağı bir değer yanlış yazılmak yerine hata fırlatır.
- **Şema odaklı dışa aktarma.** Her sütunun başlığı, değeri, biçimi ve genişliği bir kez tanımlanır; tipleri PHPStan denetler.
- **Bağımlılık yok.** Yalnızca PHP'nin yerleşik `zlib`, `mbstring` ve `json` eklentileri gerekir.

## Kurulum

```bash
composer require tamga/excel
```

PHP 8.4 veya üstü gerekir.

## Kullanım

### Excel dosyası oluşturmak

```php
use Tamga\Cell;
use Tamga\Style;
use Tamga\XlsxWriter;

$book  = new XlsxWriter();
$sheet = $book->addSheet('Products');

$sheet->row(['Product', 'Price', 'Discount', 'In stock'], Style::bold())
      ->row(['Keyboard', new Cell(49.9, Style::number(2)), new Cell(0.15, Style::percent()), true])
      ->row(['Monitor', new Cell(219.0, Style::number(2)), new Cell(0.05, Style::percent()), false])
      ->freeze(1)
      ->autoFilter();

$book->save('products.xlsx');
```

### Şema ile Excel'e veri aktarmak

Sütunları bir kez tanımlayın, ardından herhangi bir iterable verin. Sütunun değeri bir dizi anahtarı, bir `ArrayAccess` anahtarı, bir nesne özelliği ya da bir closure olabilir.

```php
use Tamga\Export;
use Tamga\Style;
use Tamga\XlsxWriter;

$book = new XlsxWriter();

Export::of($orders)
    ->column('Order', 'id')
    ->column('Date', fn (array $o) => new DateTimeImmutable($o['created_at']), Style::date())
    ->column('Customer', 'customer', width: 30)
    ->column('Total', 'total', Style::number(2))
    ->freezeHeader()
    ->autoFilter()
    ->writeTo($book->addSheet('Orders'));

$book->save('orders.xlsx');
```

### MySQL / MariaDB'den Excel'e aktarmak

Tamponsuz (unbuffered) sorgu kullanın: satırlar bellekte tutulmadan doğrudan veritabanından dosyaya gider. Örnek, yukarıdakinin devamıdır (`$book`, `Export`, `Style`); `$pdo` sizin PDO bağlantınızdır.

```php
$stmt = $pdo->prepare(
    'SELECT id, created_at, customer, total FROM orders ORDER BY id',
    [Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false],
);
$stmt->setFetchMode(PDO::FETCH_ASSOC);
$stmt->execute();

Export::of($stmt)
    ->column('Order', 'id')
    ->column('Date', fn (array $o) => new DateTimeImmutable($o['created_at']), Style::date())
    ->column('Customer', 'customer')
    ->column('Total', fn (array $o) => (float) $o['total'], Style::number(2))
    ->writeTo($book->addSheet('Orders'));
```

`pdo_mysql`, `DECIMAL` ve `DATE` sütunlarını metin olarak döndürür. Bunları yukarıdaki gibi çevirin; aksi halde Excel onları metin olarak görür.

Tamponsuz bir sonuç okunurken aynı bağlantı başka sorgu çalıştıramaz. Diğer sorguları dışa aktarmadan önce çalıştırın ya da ikinci bir bağlantı kullanın.

### Excel dosyasını indirme olarak sunmak

```php
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="orders.xlsx"');

$book->writeTo(fopen('php://output', 'wb'));
```

`writeTo()` çalışma kitabını geçici arşiv oluşturmadan doğrudan yanıtın içine sıkıştırır. Başlıkları göndermeden önce tüm sayfaları doldurun; böylece başarısız bir sorgu bozuk bir indirme yerine hata sayfası üretir.

## PHP ile Excel dosyası okumak

Büyük `.xlsx` dosyalarını belleğe yüklemeden, satır satır okuyun:

```php
use Tamga\XlsxReader;

$book = new XlsxReader('orders.xlsx');

foreach ($book->sheet('Orders')->rows() as $number => $row) {
    // 2 => [1001, DateTimeImmutable, 'Ayşe', 49.9]
}
```

`sheet()` bir ad ya da sıra numarası alır, varsayılanı ilk sayfadır; `sheetNames()` adları listeler. Anahtarlar Excel'deki satır numaralarıdır.

| Hücre | PHP değeri |
|---|---|
| Sayı | `int` ya da `float` (Excel `5` ile `5.0`'ı ayırmaz: `5` gelir) |
| Tarih biçimli sayı | `DateTimeImmutable` |
| Metin | `string` |
| Mantıksal değer | `bool` |
| Formül | kayıtlı sonucu |
| `#N/A` gibi bir hata | `CellError` |
| Boş | `null` |

### Şema ile Excel'den veri almak

`Export`'un karşılığıdır: sütunlar sıraları ne olursa olsun başlıklarıyla bulunur ve her değer istediğiniz tiptedir.

```php
use Tamga\Import;

$orders = Import::from($book->sheet('Orders'))
    ->int('id', 'Order')
    ->date('created_at', 'Date')
    ->string('customer', 'Customer', nullable: true)
    ->float('total', 'Total')
    ->column('status', 'Status', fn (mixed $value) => Status::from($value));

foreach ($orders->rows() as $number => $order) {
    // ['id' => 1001, 'created_at' => DateTimeImmutable, 'customer' => 'Ayşe', …]
}
```

Eksik bir başlık, `nullable` olmayan bir sütundaki boş hücre ya da başka tipte bir değer, hücreyi belirten bir istisna fırlatır: `Orders!B7 (column "Date"): expected a date, string given.` Boş satırlar atlanır. Başlıklar ilk satırda değilse `headerRow(3)` kullanın.

### Bozuk ve güvenilmeyen dosyalar

Satırlar dosya okunurken gelir; sağlama toplamı (checksum) ise ancak sonda karşılaştırılabilir. Sonuna kadar giden bir döngü bu yüzden doğrulanmıştır ve bozukluk istisna fırlatır; yarıda bıraktığınız bir döngünün satırları doğrulanmamıştır. Dosyanın sağlam olduğu bilinmeden hiçbir satır işlenmemeliyse önce `$book->verify()` çağırın (hızlıdır, yalnızca sıkıştırmayı açar) ya da içe aktarmayı bir veritabanı transaction'ı içinde yapın.

Küçük bir dosya devasa boyuta açılabilir. Kullanıcıların yüklediği dosyalarda dosya boyutunu kendiniz denetleyin ve sınırları düşürün:

```php
$book = new XlsxReader($path, maxPartBytes: 200_000_000, maxTotalBytes: 300_000_000);
```

| Sınır | Varsayılan |
|---|---|
| Tek sayfa, açılmış hali (`maxPartBytes`) | 16 GiB |
| Dosyanın tamamı, açılmış hali (`maxTotalBytes`) | 32 GiB |
| Paylaşımlı metinler, açılmış hali | 1 GiB ya da daha düşükse `maxPartBytes` |
| Tek satırın XML'i | 16 MiB |
| Satırdaki hücre, sayfadaki satır sayısı | Excel'in kendi sınırları |

DOCTYPE bildirimleri ve harici varlıklar reddedilir, şifreli parçalar ve bilinmeyen sıkıştırma yöntemleri istisna fırlatır ve dosyadan gelen bir adla diske hiçbir şey çıkarılmaz.

### Desteklenen ZIP özellikleri

| | Yazma | Okuma |
|---|---|---|
| ZIP | Var | Var |
| ZIP64 (4 GiB ve üzeri, 64-bit PHP) | Var, gerektiğinde | Var |
| Deflate ve sıkıştırmasız girdiler | Var | Var |
| Parola korumalı dosyalar | Yok | Yok |

### Okurken bilmekte fayda var

- Bellek birkaç MB'ta kalır; buna çalışma kitabının paylaşımlı metin tablosu eklenir: en fazla yaklaşık 45 MB, sonrasında tablo geçici bir dosyaya taşınır. Belleğiniz varsa `stringMemory:` sınırı yükseltir; çok sayıda farklı metin içeren dosyalarda bu daha hızlıdır.
- Tarihler hücredeki duvar saatini taşır; saat dilimi PHP'nin varsayılanı ya da `timezone:` ile verilendir. Diliminizde yaz saati uygulaması varsa ve dosyada atlanan saate denk gelen zamanlar bulunuyorsa `new DateTimeZone('UTC')` kullanın.
- Tarihsiz saatler ve geçen süreler (`[h]:mm`) gün cinsinden sayı olarak kalır: `0.5`, 12 saattir.
- Birleştirilmiş hücrelerde değer ilk hücrededir, diğerleri `null` gelir.
- Desteklenmeyenler: `.xls`, `.xlsb` ve parola korumalı dosyalar.

## Hata yönetimi

Tamga'nın fırlattığı her istisna `Tamga\Exception\TamgaException` arayüzünü uygular; tek bir `catch` bütün kütüphaneyi kapsar. Sınıf, neyin yanlış gittiğini söyler:

| İstisna | Anlamı | Türediği sınıf |
|---|---|---|
| `InvalidFileException` | Dosya bozuk ya da `.xlsx` değil | `RuntimeException` |
| `UnsupportedFileException` | Parola korumalı, `.xls`, `.xlsb` … | `RuntimeException` |
| `LimitExceededException` | Bir boyut ya da sayı sınırına ulaşıldı | `OverflowException` |
| `ImportException` | Başlık ya da hücre şemaya uymuyor; `sheet`, `row`, `column` ve `header` bilgisini taşır | `UnexpectedValueException` |
| `FileAccessException` | Dosya açılamıyor, okunamıyor ya da yazılamıyor | `RuntimeException` |
| `InvalidValueException` | Tamga'nın kullanamayacağı bir parametre ya da hücre değeri veya var olmayan bir dosya | `InvalidArgumentException` |
| `InvalidStateException` | Yanlış zamanda yapılan çağrı, örneğin `save()` sonrası yazmak | `LogicException` |

```php
use Tamga\Exception\ImportException;
use Tamga\Exception\LimitExceededException;
use Tamga\Exception\TamgaException;

try {
    foreach ($orders->rows() as $order) {
        // …
    }
} catch (ImportException $e) {
    echo "Row {$e->row}, column {$e->header}: {$e->getMessage()}";
} catch (LimitExceededException) {
    echo 'The file is too large.';
} catch (TamgaException $e) {
    echo 'The file could not be read.';
}
```

Kendi closure ve iterator'larınızın fırlattığı istisnalar olduğu gibi iletilir.

## Sayı biçimleri ve stiller

| Stil | Görünümü |
|---|---|
| `Style::bold()` | **Toplam** |
| `Style::number(2)` | 1.234,50 |
| `Style::percent(1)` | %7,2 |
| `Style::date()` | Okuyanın bölge ayarına göre 15.01.2026 ya da 1/15/2026 |
| `Style::dateTime()` | 15.01.2026 14:30 |
| `Style::date('yyyy-mm-dd')` | 2026-01-15 |
| `Style::format('#,##0.00 "₺"')` | 1.234,50 ₺ |
| `Style::format('00000')` | 00042 |
| `Style::format('#,##0.00;[Red]-#,##0.00')` | negatif sayılar kırmızı |

Ondalık ve binlik ayırıcılar dosyaya yazılmaz; Excel bunları okuyanın bölge ayarına göre gösterir. `Style::format()` herhangi bir Excel sayı biçimi kodunu kabul eder; metinleri ve para birimi sembollerini çift tırnak içine alın. Stiller değiştirilemez (immutable) ve birleştirilebilir: `Style::number(2)->withBold()`. Bir stil tüm satıra, sıra numarasıyla sütunlara (`[2 => Style::number(2)]`) ya da tek bir `Cell`'e uygulanabilir.

## Bilmekte fayda var

- Bir çalışma kitabı tek kullanımlıktır. `save()` ya da `writeTo()` çağrıldıktan sonra kapanır; yeni yazma denemeleri `InvalidStateException` fırlatır.
- `save()` önce geçici bir dosyaya yazar, sonra onu hedefe taşır. Başarısız bir dışa aktarma yarım dosya bırakmaz.
- Sayfa adları Excel kurallarına uyarlanır (en fazla 31 karakter, `[ ] : * ? / \` yok) ve tekilleştirilir.
- Tarihler saat dilimi çevrilmeden, duvar saati olarak yazılır.
- 15 haneden uzun tamsayılar hiçbir hane kaybolmasın diye metin olarak yazılır.
- Satır sonu içeren metinler hücrede birden fazla satıra kaydırılarak gösterilir.
- Sütun genişlikleri otomatik hesaplanır; `columnWidths()` ya da sütunun `width:` parametresiyle elle verilebilir.
- 4 GiB ve üzerindeki sayfalar ve çalışma kitapları otomatik olarak ZIP64 biçiminde yazılır (64-bit PHP); daha küçük dosyalar en geniş uyumluluk için düz ZIP olarak kalır. Excel'in kendi sınırları yine geçerlidir: sayfa başına 1.048.576 satır ve 16.384 sütun.
- Satırlar yazılırken sıkıştırılır; geçici dosyalar diskte yaklaşık bitmiş dosya kadar yer kaplar ve kaydetme çoğunlukla bunları kopyalamaktan ibarettir.
- Dosyalar hız için varsayılan olarak deflate düzey 1 ile sıkıştırılır. Daha küçük dosya için (yaklaşık beşte bir daha küçük, biraz daha yavaş) daha yüksek bir düzey verin: `new XlsxWriter(compression: 6)`; `0` sıkıştırmadan saklar.
- Üretim ortamında en iyi hız için OPcache'i (isterseniz JIT'i de) açın; hücre başına harcanan süreyi yaklaşık üçte bir azaltır.
- Kapsam dışı: formüller, renkler, kenarlıklar, birleştirilmiş hücreler, grafikler ve var olan dosyaları düzenleme. Bunlar için [PhpSpreadsheet](https://github.com/PHPOffice/PhpSpreadsheet)'e bakın.

## Sürümler ve uyumluluk

Tamga [Semantic Versioning](https://semver.org/lang/tr/) kurallarına uyar. 1.0'dan itibaren açık API'yi kullanan kod bütün 1.x sürümlerinde çalışmaya devam eder. O zamana kadar 0.x ara sürümlerinde kırıcı değişiklik olabilir; bunlar [değişiklik günlüğünde](CHANGELOG.md) (İngilizce) belirtilir.

- **Kapsanan:** `Tamga` ve `Tamga\Exception` altındaki sınıflar; bunların açık metotları, parametre adları, özellikleri ve sabitleri; hangi sorunda hangi istisna sınıfının fırlatıldığı.
- **Kapsanmayan:** `Tamga\Internal` altındaki ya da `@internal` işaretli her şey, istisna mesajlarının metni, yazılan dosyanın bayt bayt içeriği ve otomatik sütun genişlikleri.
- Güvenilmeyen dosyaları okurken uygulanan **sınırlar**, güvenlik gerektirirse her sürümde sıkılaşabilir.
- **PHP:** 8.4 ve 8.5 desteklenir ve test edilir. Güvenlik güncellemesi almayan bir PHP sürümünün desteği bir ara sürümde kaldırılabilir; Composer bu durumda uygun olan son sürümü kurmaya devam eder.

## Katkıda bulunmak

Hata bildirimleri, fikirler ve pull request'ler memnuniyetle karşılanır. Başlamak için [CONTRIBUTING.md](CONTRIBUTING.md) dosyasına bakın.

## Lisans

Tamga, [MIT lisansı](LICENSE) ile lisanslanmış açık kaynaklı bir yazılımdır.
