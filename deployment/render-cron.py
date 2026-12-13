#!/usr/bin/env python3
"""Render cron configuration for review; does not install it."""
import argparse,re
from pathlib import Path
p=argparse.ArgumentParser(); p.add_argument('--root',required=True); p.add_argument('--host',required=True); a=p.parse_args()
if not re.fullmatch(r'[A-Za-z0-9.-]+',a.host): p.error('Invalid hostname')
if not re.fullmatch(r'/[A-Za-z0-9_./-]+',a.root): p.error('Invalid path')
module=Path(a.root).resolve()/'interface/modules/custom_modules/oe-module-faxsms'
if not re.fullmatch(r'/[A-Za-z0-9_./-]+',str(module)): p.error('Unsafe resolved path')
for worker in ['enterprise_inbound_worker.php','enterprise_status_worker.php']:
 if not (module/worker).is_file(): p.error('Missing worker: '+worker)
print('OPENEMR_FAX_HOST='+a.host)
for worker,timeout,args,log in [('enterprise_inbound_worker.php',55,' --apply','inbound.log'),('enterprise_status_worker.php',50,'','worker.log')]:
 print(f'* * * * * www-data cd {module} && /usr/bin/timeout {timeout}s /usr/bin/php -d xdebug.mode=off {worker}{args} >> /var/lib/openemr-fax-status/{log} 2>&1')
