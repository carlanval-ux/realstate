<?php

/** «CASAFARI» (App\Casafari, App\Filament\Casafari): bireysel satıcılar, raporlar, bölgeler ve harcama. */
return [
    'sin_clave' => ['titulo' => 'CASAFARI anahtarı eksik', 'texto' => 'Anahtar olmadan sorgu yapılamaz.', 'enlace' => 'Hizmet sağlayıcılarında ekle'],
    'operaciones' => ['sale' => 'Satılık', 'rent' => 'Kiralık'],
    'lugares' => ['region' => 'Bölge', 'province' => 'İl', 'city' => 'Belediye', 'district' => 'İlçe', 'neighbourhood' => 'Mahalle', 'development' => 'Site'],
    'grupos' => ['vivienda' => 'Daireler', 'casa' => 'Müstakil evler', 'local' => 'Dükkân ve ofisler'],
    'tipos' => ['plot' => 'Arsa', 'urban_plot' => 'İmarlı arsa', 'room' => 'Oda', 'garage' => 'Garaj', 'parking' => 'Otopark yeri', 'storage' => 'Depo', 'warehouse' => 'Ambar', 'industrial' => 'Sanayi yapısı', 'building' => 'Bina', 'hotel' => 'Otel', 'other' => 'Diğer', 'apartment' => 'Daire', 'studio' => 'Stüdyo', 'duplex' => 'Dubleks', 'penthouse' => 'Çatı katı', 'house' => 'Ev', 'townhouse' => 'Sıra ev', 'villa' => 'Villa', 'chalet' => 'Müstakil ev', 'country_house' => 'Kır evi', 'bungalow' => 'Bungalov', 'country_estate' => 'Çiftlik', 'retail' => 'Dükkân', 'office' => 'Ofis', 'other_commercial' => 'Ticari alan', 'otro' => 'Gayrimenkul'],
    'estados' => ['nuevo' => 'Yeni', 'no_contesta' => 'Cevap yok', 'contactado' => 'Görüşüldü', 'cita' => 'Randevu', 'captado' => 'Kazanıldı', 'descartado' => 'Elendi'],
    'motivos' => ['zona' => 'Bölge ilgimizi çekmiyor', 'no_quiere' => 'Acente istemiyor', 'vendido' => 'Satılmış veya kiralanmış', 'agencia' => 'Bu bir acente', 'precio' => 'Fiyat piyasa dışı', 'no_encaja' => 'Bize uygun değil', 'otro' => 'Diğer'],
    'situacion' => ['active' => 'Yayında', 'inactive' => 'Kaldırıldı', 'hold' => 'Beklemede', 'sold' => 'Satıldı', 'rented' => 'Kiralandı', 'reserved' => 'Rezerve', 'none' => '—'],
    'conservacion' => ['new' => 'Sıfır', 'very-good' => 'Çok iyi', 'good' => 'İyi', 'used' => 'Kullanılmış', 'ruin' => 'Tadilat gerekli', 'other' => 'Diğer'],
    'eventos' => ['new' => 'Yayınlandı', 'price_change' => 'Fiyat değişikliği', 'decrease' => 'Fiyat indirimi', 'increase' => 'Fiyat artışı', 'status_change' => 'Durum değişikliği', 'removed' => 'Kaldırıldı', 'sold' => 'Satıldı', 'rented' => 'Kiralandı'],

    'gasto' => [
        'precio' => ':euros (:tokens token)',
        'precio_entre' => ':min ile :max arası (:tokens token)',
        'precio_diario' => 'her seferinde :dia; ayda :mes',
        'coste' => 'Maliyet: :precio',
        'aceptar' => 'Fiyatı kabul et',
        'recordatorio_titulo' => 'Harcamayı onayla',
        'recordatorio' => 'Bu işlemin maliyeti: :precio. Onaylıyor musun?',
        'confirmar' => 'Evet, çalıştır',
        'cubierto' => '«:plan» planında kalan :quedan tokendan düşülür: ayrıca ödeme yapılmaz.',
        'gratis_agotado' => '«:plan» planında :quedan token kaldı ve yetmiyor: AI Agent planı (aylık 49 €) alınana veya token satın alınana kadar CASAFARI reddeder.',
        'aparte' => '«:plan» planında :quedan token kaldı ve yetmiyor: :aparte, önceden satın alınan tokenlarla ayrıca ödenir.',
        'saldo_desconocido' => 'CASAFARI bakiyesi şu anda okunamıyor; planın karşılayıp karşılamadığı bilinmiyor.',
        'tipos' => ['corredor' => 'Koridorun beş aramasını aç', 'alerta' => 'Uyarı oluştur', 'anuncio' => 'İlan raporu', 'cartera' => 'Kendi gayrimenkulümüzü değerle', 'zona' => 'Bölge raporu', 'particulares' => 'Bireysel satıcı ara', 'diaria' => 'Otomatik aramayı planla'],
        'explicacion' => [
            'corredor' => 'Camp de Morvedre ve València’yı (her iş günü) ve üç L’Horta comarcasını (pazartesi, çarşamba, cuma) birlikte 7:30’a programlar. Her biri öncekinin bittiği yerden başlar. Duraklatana kadar yeniden sormaz ve aylık sınırda kendi durur.',
            'alerta' => 'CASAFARI panele haber vermeye başlar. Oluştururken ve her bildirim için, sınırına kadar ödenir.',
            'anuncio' => 'Gayrimenkulü kimin, hangi portallarda, ne zamandan beri yayınladığı ve fiyat indirimleri. Değerlemeyle birlikte piyasa fiyatı ve benzer on gayrimenkul.',
            'cartera' => 'Gayrimenkullerimizden birinin piyasa fiyatı ve bir kilometre içindeki en benzer on gayrimenkul.',
            'zona' => 'Son on iki ayın metrekare fiyatı, fiyat dağılımı ve satılma veya kiralanma süresi.',
            'particulares' => 'Son aramadan beri yayınlanan bireysel ilanları getirir. Fiyat ilan sayısına bağlıdır ve gösterilen üst sınırı aşmaz.',
            'diaria' => 'Seçtiğin günlerde 7:30\'da son aramadan beri yeni ilanları getirir; saat 10:00\'da seçilen kişilere e-posta ve WhatsApp ile haber verir. Tatile denk gelirse bir sonraki iş günü arar. Kapatana kadar tekrar sormaz; aylık sınırda kendiliğinden durur.',
        ],
    ],

    'avisos' => [
        'diario' => ['titulo' => 'CASAFARI: bugün :gastado harcandı', 'texto' => 'Bugünkü CASAFARI harcaması :gastado (:tokens token) oldu ve :aviso günlük uyarı sınırını geçti.'],
        'semanal' => ['titulo' => 'CASAFARI: bu hafta :gastado harcandı', 'texto' => 'Bu haftaki CASAFARI harcaması :gastado (:tokens token) oldu ve :aviso haftalık uyarı sınırını geçti.'],
        'mensual' => ['titulo' => 'CASAFARI: bu ay :gastado harcandı', 'texto' => 'Bu ayki CASAFARI harcaması :gastado (:tokens token) oldu ve :aviso aylık uyarı sınırını geçti.'],
        'limite' => ['titulo' => 'CASAFARI: aylık sınıra ulaşıldı', 'texto' => ':limite aylık sınırına ulaşıldı. Gelecek aya kadar veya Hizmet sağlayıcılarında sınırı yükseltene kadar panel ücretli sorgu yapmaz.'],
        'saldo' => ['titulo' => 'CASAFARI: :quedan token kaldı', 'texto' => 'CASAFARI «:plan» planında :quedan token kaldı. Bitince sonraki sorgular ücretli olur.'],
        'gratis_agotado' => ['titulo' => 'CASAFARI: ücretsiz plan bitti', 'texto' => ':quedan ücretsiz token kaldı, yeni bir aramaya yetmiyor. Devam etmek için CASAFARI konsolunda AI Agent planı (aylık 49 €, 1.500 token) alınmalı.'],
        'agotado' => ['titulo' => 'CASAFARI: planın tokenları bitti', 'texto' => '«:plan» planında :quedan token kaldı. Yenilenene kadar her sorgu, en az 20 €\'luk önceden alınan tokenlarla ayrıca ödenir (token başına 0,04 €).'],
    ],

    'particulares' => [
        'anuncios' => 'İlanlar', 'graficas' => 'Grafikler', 'tarjetas' => ['publicados' => 'Yayınlanan', 'con_telefono' => 'Telefonlu', 'llamados' => 'Aranan', 'con_cita' => 'Randevulu', 'captados' => 'Portföye alınan'], 'por_publicacion' => 'yayın tarihine göre', 'por_localidad' => 'Yerleşime göre', 'por_portal' => 'Portala göre',
        'menu' => 'Bireysel satıcılar', 'titulo' => 'Gayrimenkulünü kendisi yayınlayanlar',
        'aviso_titulo' => 'Aramadan önce',
        'aviso' => 'Yalnızca o gayrimenkul için ara; baştan kim olduğunu ve ilanı gördüğünü söyle, bir daha aranmamayı isteyebileceğini açıkla. İsterse «Bir daha arama»ya bas: verileri silinir ve bir daha görünmez. Toplu mesaj yok. Veriler 12 ay sonra kendiliğinden silinir.',
        'visto' => 'Yayın', 'anuncio' => 'İlan', 'ver' => 'İlanı gör', 'ver_en' => 'İlanı gör: :portal', 'precio' => 'Fiyat', 'dormitorios' => 'Oda', 'telefono' => 'Telefon', 'sin_telefono' => 'Telefon yok', 'mismo_telefono' => 'bu telefon :n ilanda var',
        'estado' => 'Durum', 'asignado' => 'Sorumlu', 'nota' => 'Not', 'ciudad' => 'Yerleşim', 'sin_localidad' => 'Yerleşim belirlenmedi', 'desde' => 'En az', 'hasta' => 'En çok', 'filtros' => 'Filtreler', 'sin_descartados' => 'Elenenler hariç hepsi', 'mas_filtros' => 'Diğer filtreler', 'descartar' => 'Seçilenleri ele', 'descartar_ayuda' => 'Görevlerden çıkarılır ve aranmaları gerekmez. Randevusu olanlara ve portföye alınanlara dokunulmaz. Yanlışlık olursa elenenleri filtreleyin, seçin ve «Geri al» düğmesine basın.', 'descartados' => '{0} Hiçbiri elenmedi|{1} :n ilan elendi|[2,*] :n ilan elendi', 'asignados' => '{0} Hiçbiri atanmadı|{1} :n ilan atandı|[2,*] :n ilan atandı', 'recuperar' => 'Geri al', 'recuperar_ayuda' => 'Aranmadan elenenler yeniden aranacaklar listesine döner.', 'recuperados' => '{0} Hiçbiri geri alınmadı|{1} :n ilan geri alındı|[2,*] :n ilan geri alındı', 'masivo_resto' => 'Diğerleri olduğu gibi kaldı.', 'operacion' => 'İşlem', 'con_telefono' => 'Telefonlu',
        'llamada' => 'Aramayı kaydet', 'asignar' => 'Ata', 'informe' => 'Gayrimenkul raporu', 'guardado' => 'Arama kaydedildi',
        'motivo' => 'Eleme nedeni', 'volver_en' => 'Tekrar arama tarihi', 'volver_en_ayuda' => 'O gün sorumlu kişinin panosunda görünür. Boş bırakılırsa hatırlatılmaz.', 'volver_el' => ':fecha tarihinde tekrar ara', 'volver_filtro' => 'Tekrar arama tarihi olanlar',
        'volver_tarea' => 'Görev: tekrar ara', 'volver_tarea_ayuda' => 'Bugüne veya geçmiş bir güne bıraktığın bireysel satıcılar. Arama kaydedilince kalkarlar.',
        'informado' => 'Verisinin nereden geldiğini ve itiraz edebileceğini söyledim', 'informado_ayuda' => 'İlk görüşmede zorunludur (GDPR madde 14).',
        'oposicion' => 'Bir daha arama', 'oposicion_ayuda' => 'Tüm ilanlarındaki verileri silinir ve bir daha görünmez. Geri alınamaz.', 'oposicion_hecha' => 'Veriler silindi: bir daha görünmeyecek', 'oposicion_avisar' => 'Ekipten biri telefonu başka bir yere not ettiyse o da silmeli.',
        'vacio' => 'Henüz bireysel satıcı yok', 'vacio_ayuda' => 'Bir yöneticinin bölge eklemesi ve arama yapması gerekir.',
    ],

    'diario' => [
        'titulo' => 'Yeni bireysel satıcılar', 'asunto' => '{1} Aranacak :n yeni bireysel satıcı|[2,*] Aranacak :n yeni bireysel satıcı', 'nuevos' => '{0} İlan kalmadı|{1} :n yeni ilan|[2,*] :n yeni ilan', 'nada' => 'Bugün yeni bireysel satıcı yok',
        'abrir_pdf' => 'Raporu aç (PDF)', 'abrir_lista' => 'Listeye git', 'telefonos' => 'Telefonlar rapordadır. Rapor :dias gün boyunca giriş yapmadan açılır: başkasına iletme, bireysel satıcıların verilerini içerir.', 'whatsapp' => "Telefonlarla birlikte PDF rapor: :url\n\nBağlantı :dias gün geçerlidir. Başkasına iletme: bireysel satıcıların verilerini içerir.",
        'dormitorios' => ':n oda', 'mas' => 'Raporda :n ilan daha var.', 'sin_zona' => 'Diğer bölgeler', 'pie' => 'Kişisel veri içeren iç belge: iletme. CASAFARI verileri.',
        'tarea' => 'Görev: yeni bireysel satıcıları ara', 'tarea_ayuda' => 'Tüm aramalar kaydedilince kendiliğinden kalkar. Başka güne bıraktıkların o gün geri gelir.', 'anuncios' => 'İlanlar', 'por_llamar' => 'Aranacak', 'hecha' => 'Yapıldı olarak işaretle', 'hecha_ayuda' => 'Bildirimi alan herkesin panosundan kalkar. Aranmayan ilanlar bireysel satıcılar listesinde kalır.',
    ],

    'zonas' => [
        'menu' => 'Otomatik kazanım', 'titulo' => 'Sahibinden ilanların otomatik kazanımı', 'parada_titulo' => 'CASAFARI: «:lugar» artık aranmıyor', 'parada' => 'Arka arkaya üç iş günü başarısız oldu ve kendini kapattı. Neden: :motivo', 'ayuda' => 'Bir şehirde tek bir arama, günde kaç bireysel ilan çıktığını ve aylık maliyetini ölçer. Buna göre ne sıklıkta aranacağına karar verirsin. Şehir seçmek ücretsizdir; aramadan önce fiyatı görürsün.',
        'elegir' => 'Şehirleri seç', 'elegir_ayuda' => 'Comunitat Valenciana içinde arama yapmak istediğin belediyeleri, bölgeleri (comarca) veya illeri işaretle. İşaretlemek ücretsizdir: sonra her şehir için yalnızca bir kez mi yoksa ne sıklıkta mı aranacağına karar verirsin. Bir bölge veya il tek bir sorgudur ve bir şehir kadar tutar: planlarsan şehirlerini ayrıca planlama, yoksa iki kez ödersin. CASAFARI için Sagunto ve Puerto de Sagunto iki ayrı yerdir: Camp de Morvedre bölgesi ikisini de kapsar.', 'ciudades' => 'Şehirler, bölgeler veya il', 'provincias' => 'Bütün il', 'comarcas' => 'Bütün bölge (comarca)', 'comarca' => ':nombre bölgesi', 'provincia' => ':nombre ili', 'operacion_nuevas' => 'Ekleyeceklerin işlem türü', 'guardadas' => 'Şehirler kaydedildi',
        'volumen' => 'Günlük yeni ilan', 'sin_medir' => 'Ölçülmedi', 'coste_mes' => 'Aylık maliyet', 'desde' => 'en az', 'a_mano' => 'Yeri elle seç', 'ninguna_encendida' => 'Şu anda planlanmış arama yok.', 'total' => '{1} :n şehir planlandı: ayda yaklaşık :precio.|[2,*] :n şehir planlandı: ayda yaklaşık :precio.',
        'lugar' => 'Yer', 'lugar_ayuda' => 'En az üç harf yaz: belediye, ilçe veya mahalle. Ücretsiz planda günde on yer sorgulanabilir.', 'venta_y_alquiler' => 'Satılık ve kiralık',
        'dias_atras' => 'İlk aramada geriye dönük gün', 'diaria' => 'Sıklık', 'apagada' => 'Kapalı', 'encender' => 'Planla', 'cambiar' => 'Sıklık', 'apagar' => 'Kapat', 'diaria_activada' => 'Arama 7:30 için planlandı',
        'dias' => 'Arama günleri', 'dias_ayuda' => 'Beşi de seçiliyse her iş günü; yalnızca biri seçiliyse haftada bir kez. Her arama bir öncekinin bittiği yerden başlar.', 'cada_dia' => 'Her iş günü', 'semanal' => 'Haftada bir: :dia', 'si_semanal' => ':frecuencia. Haftada bir: :euros',
        'avisos' => 'Bildirimleri kim alır', 'personas' => 'Kişiler', 'avisos_guardados' => 'Bildirimler kaydedildi', 'avisan' => 'Bildirim alanlar: :personas.', 'avisos_ayuda' => 'Her kişi e-postayı, raporlu WhatsApp mesajını ve panosundaki görevi alır. Birden fazla kişi seçersen görevi paylaşırlar: biri yapıldı olarak işaretleyince herkesten kalkar.',
        'ultima' => 'Son arama', 'buscar' => 'Şimdi ara', 'quitar' => 'Kaldır', 'quitar_ayuda' => 'Bu bölgede artık aranmaz. Bulunmuş bireysel satıcılar kalır.', 'vacio' => 'Bölge yok',
        'resultado' => ':nuevos yeni ilan; :repetidos zaten vardı.', 'resultado_parcial' => ':nuevos yeni ilan; :repetidos zaten vardı. Daha fazlası vardı ve azami harcamada durdu: kalanı sonraki aramada gelir.',
    ],

    'informes' => [
        'menu' => 'Raporlar', 'titulo' => 'CASAFARI raporları', 'ayuda' => 'Her rapor saklanır: yeniden açmak ücretsizdir.', 'informe' => 'Rapor',
        'nuevo_anuncio' => 'Bir ilan için', 'nuevo_cartera' => 'Kendi gayrimenkulümüz için', 'nuevo_zona' => 'Bir bölge için', 'tipo_anuncio' => 'İlan raporu', 'tipo_cartera' => 'Kendi gayrimenkulümüzün değerlemesi', 'tipo_zona' => 'Bölge raporu', 'tipo_consulta' => 'Sorgu',
        'enlace' => 'İlan bağlantısı', 'enlace_ayuda' => 'İlanın portaldaki veya acentenin sitesindeki tam adresi.', 'con_valoracion' => 'Benzer on gayrimenkulle değerleme ekle', 'inmueble' => 'Gayrimenkul', 'tipo_inmueble' => 'Gayrimenkul türü',
        'fecha' => 'Tarih', 'tipo' => 'Tür', 'autor' => 'Hazırlayan', 'coste' => 'Maliyet', 'volver' => 'Raporlara dön', 'imprimir' => 'Yazdır veya PDF kaydet', 'vacio' => 'Henüz rapor yok', 'vacio_ayuda' => 'Raporları yöneticiler oluşturur; ekip görebilir.',
    ],

    'hoja' => [
        'operacion' => 'İşlem', 'precio' => 'Fiyat', 'precio_m2' => 'm² fiyatı', 'superficie' => 'Alan', 'parcela' => 'Arsa', 'dormitorios' => 'Yatak odası', 'banos' => 'Banyo', 'ano' => 'Yapım yılı', 'energia' => 'Enerji sınıfı', 'conservacion' => 'Durum', 'estado' => 'İlan durumu', 'desde' => 'Başlangıç', 'lugar' => 'Yer', 'referencia' => 'Referans',
        'ver_anuncio' => 'İlanı gör', 'ver' => 'Gör', 'valoracion' => 'Yaklaşık değerleme', 'rapida' => 'Hızlı satış', 'mercado' => 'Piyasa fiyatı', 'alto' => 'Piyasa üstü', 'medias' => 'Benzerlerin ortalaması: :precio (:m2), piyasada :dias gün.', 'sin_valoracion' => 'Değerleme yok: :motivo',
        'comparables' => 'Benzer gayrimenkuller', 'distancia' => 'Uzaklık', 'dias' => 'Gün', 'anuncios' => 'Nerede yayınlanıyor', 'donde' => 'Nerede', 'agencia' => 'Acente', 'historial' => 'Geçmiş', 'fecha' => 'Tarih', 'que' => 'Ne oldu', 'antes' => 'Önce', 'despues' => 'Sonra',
        'evolucion' => 'Aylara göre m² fiyatı', 'precios' => 'Fiyat dağılımı', 'tiempos' => 'Piyasada kalma süresi', 'tramo' => 'Fiyat aralığı', 'inmuebles' => 'Gayrimenkul', 'dias_media' => 'Ortalama gün', 'media' => 'ortalama burada', 'falta' => '«:parte» eksik: :motivo',
        'nota' => ':fecha tarihli CASAFARI verileri; satış değil ilan fiyatlarıdır. Yaklaşık ticari değerlemedir, resmî ekspertiz değildir.',
    ],

    'periodo' => [
        'titulo' => 'Dönem', 'elegir' => ['hoy' => 'Bugün', 'semana' => '7 gün', 'mes' => 'Bir ay', 'trimestre' => 'Üç ay', 'ano' => 'Bir yıl', 'fechas' => 'Tarih seç'], 'desde' => 'Başlangıç', 'hasta' => 'Bitiş',
        'rango' => ':desde – :hasta', 'por' => ['dia' => 'günlere göre', 'semana' => 'haftalara göre', 'mes' => 'aylara göre'], 'actual' => 'Bu dönem', 'anterior' => 'Önceki dönem',
        'mas' => 'Öncekinden :n fazla', 'menos' => 'Öncekinden :n az', 'igual' => 'Öncekiyle aynı', 'tabla' => 'Sayıları gör', 'vacio' => 'Bu dönemde bir şey yok',
    ],

    'consumo' => [
        'evolucion' => 'Gelişim', 'gastado' => 'Harcanan (€)', 'en_que' => 'Neye', 'precios_pestana' => 'Fiyatlar ve plan',
        'menu' => 'Harcama', 'titulo' => 'CASAFARI harcaması', 'configurar' => 'Uyarı ve sınırları ayarla', 'quedan' => 'Kalan token', 'plan' => '«:plan» planı', 'sin_respuesta' => 'CASAFARI şu anda yanıt vermiyor', 'hasta' => 'Son 7 günün hızıyla :fecha tarihine kadar yeter', 'parada' => 'Hesap durduruldu: :motivo',
        'periodos' => ['diario' => 'Bugün', 'semanal' => 'Bu hafta', 'mensual' => 'Bu ay'], 'tokens' => ':n token', 'aviso_en' => ':euros olunca uyarı', 'tope' => 'Sınır: :euros olunca panel sorgulamayı durdurur',
        'cuando_titulo' => 'Ne zaman ödenir', 'ahora' => 'şimdi',
        'cuando' => [
            'gratis' => ['titulo' => '1. Ücretsiz plan', 'texto' => 'Süresiz 1.000 deneme tokenı. Bitene kadar ödeme yok. Bitince CASAFARI yanıt vermez: sürpriz ücret olmaz.'],
            'plan' => ['titulo' => '2. AI Agent planı', 'texto' => 'KDV hariç aylık 49 €, 1.500 token. Buna sığan ayrıca ödenmez. Artanlar sonraki aya geçmez.'],
            'aparte' => ['titulo' => '3. Planın üstü', 'texto' => 'KDV hariç token başına 0,04 €; yalnızca önceden, en az 20 €\'luk alınan tokenlarla. Yoksa CASAFARI sorguyu reddeder.'],
        ],
        'precios_titulo' => 'Her işlemin maliyeti', 'precios_nota' => 'Yalnızca yöneticiler, iki onayla çalıştırır. 1 token = 0,04 €, KDV hariç.',
        'precios' => ['anuncio' => 'İlan raporu', 'anuncio_valoracion' => 'Değerlemeli ilan raporu', 'cartera' => 'Kendi gayrimenkulümüzü değerle', 'zona' => 'Bölge raporu', 'particulares' => 'Bir bölgede bireysel satıcı ara'],
        'movimientos' => 'Tüm harcamalar', 'fecha' => 'Tarih', 'operacion' => 'Sorgu', 'quien' => 'Kim', 'coste' => 'Maliyet', 'resultado' => 'Sonuç', 'correcta' => 'Tamam', 'automatica' => 'Otomatik arama', 'fuera' => 'Panel dışında', 'periodo' => 'Dönem', 'vacio' => 'Henüz harcama yok',
        'operaciones' => ['alerta_crear' => 'Uyarı oluşturma', 'alerta' => 'Uyarı bildirimi', 'particulares' => 'Bireysel satıcı sayfası', 'comparables' => 'Benzerlerle değerleme', 'resolver' => 'İlanın gayrimenkulünü bul', 'inmueble' => 'Gayrimenkul kaydı', 'evolucion' => 'Fiyat gelişimi', 'precios' => 'Fiyat dağılımı', 'tiempos' => 'Piyasada kalma süresi', 'fuera_del_panel' => 'Claude veya konsoldan harcanan'],
    ],

    'claude' => [
        'titulo' => 'CASAFARI\'yi Claude\'a bağla', 'ayuda' => 'Claude\'a CASAFARI verileriyle soru sormak için. Dikkat: Claude\'dan yapılanlar aynı hesaptan harcar ve bu paneldeki iki onaydan geçmez; burada «Panel dışında» olarak görünür.',
        'pasos' => [
            'claude.ai\'de Customize → Connectors bölümünü aç, «+» → «Add custom connector»a bas.',
            'Ad: Casafari. Adres: :direccion',
            '«Connect»e bas ve şirketin CASAFARI hesabıyla giriş yap.',
            'Ücretsiz denemek için Claude\'a sor: «CASAFARI\'de kaç tokenım kaldı?».',
        ],
    ],

    'errores' => [
        'en_marcha' => 'Bu arama zaten sürüyor. Bitmesini bekleyin.',
        'ciudad' => '«:ciudad» CASAFARI içinde kesin olarak bulunamadı. Satırındaki üç noktaya, sonra «Yeri elle seç» düğmesine bas. Harcama yapılmadı.', 'sin_clave' => 'CASAFARI anahtarı eksik.', 'solo_administradores' => 'Ücretli sorguları yalnızca yöneticiler çalıştırabilir.', 'limite' => 'Yapılmadı: :limite aylık sınırını aşardı (şu ana kadar :gastado). Hizmet sağlayıcılarında değiştirilir.',
        'sin_respuesta' => 'CASAFARI yanıt vermedi. İki kez ödememek için kendiliğinden tekrarlanmaz: yeniden çalıştırmadan önce «Harcama»ya bak.', 'otro' => 'CASAFARI sorguyu reddetti (:codigo). :detalle',
        'enlace' => 'Bu bağlantı bir ilan adresi değil.', 'anuncio_no_encontrado' => 'CASAFARI bu ilanı tanımıyor. Aynı gayrimenkulün başka portaldaki bağlantısını dene.', 'sin_valoracion' => 'ilan konum vermiyor veya bu tür karşılaştırılamıyor.',
        'tipo_no_comparable' => 'Bu gayrimenkul türü CASAFARI\'de karşılaştırılamaz.', 'sin_ubicacion' => 'Bu gayrimenkulün haritada konumu yok. Adresini düzelt ve yeniden dene.', 'sin_superficie' => 'Gayrimenkulün alanı eksik.',
        'payment_required' => 'CASAFARI tokenları bitti. Konsolunda plan veya token alınmalı.', 'usage_limit_reached' => 'CASAFARI üç saatlik harcamayı sınırlar. Daha sonra dene.', 'request_limit_reached' => 'CASAFARI\'ye art arda çok fazla sorgu yapıldı. Bir dakika bekleyip yeniden dene.', 'daily_limit_reached' => 'CASAFARI\'nin bugünkü üst sınırına ulaşıldı.',
        'invalid_credential' => 'CASAFARI kayıtlı anahtarı kabul etmiyor.', 'unauthorized' => 'CASAFARI kayıtlı anahtarı kabul etmiyor.', 'credential_revoked' => 'CASAFARI anahtarı iptal edilmiş: konsolunda yenisini oluştur.', 'account_suspended' => 'CASAFARI hesabı askıya alınmış.', 'not_entitled' => 'CASAFARI planı bu sorguyu içermiyor.',
    ],
];
