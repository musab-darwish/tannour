# نشر نسخة العرض

لنسخة العرض العامة فقط (`DEMO_MODE`): بياناتها وهمية وتُبنى من جديد كل 6 ساعات. **ليست لمخبز حقيقي**: لا نسخ احتياطية فيها. المخبز الحقيقي يحتاج إعداداً آخر: خادم بنسخ احتياطية خارجه.

## ما تحتاجه

- خادم VPS بنظام **Ubuntu 24.04**، وذاكرة 2 غيغا على الأقل، وعليه مفتاح SSH الخاص بك.
- عنوان مجاني من [duckdns.org](https://www.duckdns.org): أنشئ اسماً مثل `tannour` واكتب فيه عنوان IP للخادم.

إن لم يكن عندك مفتاح SSH فأنشئه مرة واحدة، ثم انسخ السطر الذي يعرضه الأمر الثاني إلى صفحة المزوّد وأنت تنشئ الخادم. المفتاح الآخر (بلا `.pub`) لا يخرج من جهازك أبداً.

```powershell
ssh-keygen -t ed25519
```

```powershell
Get-Content $HOME\.ssh\id_ed25519.pub
```

## أول مرة

من مجلد المشروع، مع وضع عنوان IP مكان `SERVER_IP` واسمك مكان `tannour.duckdns.org`.

1. أرسل السكربتات إلى الخادم:

   ```powershell
   scp deploy/setup.sh deploy/check.sh root@SERVER_IP:
   ```

2. جهّز الخادم (بضع دقائق، وإعادته آمنة):

   ```powershell
   ssh root@SERVER_IP bash setup.sh tannour.duckdns.org
   ```

3. انشر الموقع:

   ```powershell
   powershell -ExecutionPolicy Bypass -File deploy\deploy.ps1 root@SERVER_IP
   ```

4. افحصه. كل سطر يجب أن يبدأ بـ `ok`:

   ```powershell
   ssh root@SERVER_IP bash check.sh tannour.duckdns.org
   ```

## كل تحديث بعدها

احفظ تغييراتك في commit، ثم كرّر الخطوة 3 وحدها. يُجهَّز الإصدار الجديد بجانب القديم، ولا يتبدّل الموقع إلا حين يكتمل. وتُبنى بيانات العرض من جديد مع كل نشر.

## إن تعطّل شيء

| المشكلة | ما تفعله |
| --- | --- |
| المتصفح لا يثق بالشهادة | تأكد أن العنوان في DuckDNS هو IP الخادم، وانتظر دقائق، ثم `ssh root@SERVER_IP systemctl restart caddy` |
| صفحة خطأ | `ssh root@SERVER_IP "tail -n 40 /var/www/tannour/storage/logs/*.log"` |
| تغيير العنوان | كرّر الخطوة 2 بالعنوان الجديد |

## كيف يعمل

- **Caddy** يستقبل الزوار، ويجلب شهادة HTTPS ويجددها وحده، ويسلّم الطلب إلى **PHP**. و**MySQL** لا يسمع إلا الخادم نفسه.
- الكود ملك `root`، فلا يستطيع الموقع تغيير كوده لو اختُرق؛ يكتب في `storage` فقط.
- كلمة مرور قاعدة البيانات ومفتاح التطبيق يولّدهما السكربت على الخادم في `/var/www/tannour/.env`، ولا يراهما أحد.
- التحديثات الأمنية للنظام وPHP وMySQL وCaddy تُثبَّت وحدها. حزم Laravel تتحدث مع النشر، وCI ينبّه إلى ثغراتها.
- كل تغيير في `deploy/` يُجرَّب على GitHub على خادم Ubuntu فارغ (`.github/workflows/deploy.yml`).
