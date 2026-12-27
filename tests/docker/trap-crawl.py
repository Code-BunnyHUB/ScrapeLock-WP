# Crawlers as people write them (trap.sh). trap-crawl.py <kind>; H = start address, U = a Chrome User-Agent.
import os, re, sys
from urllib.parse import urljoin, urldefrag
kind, H, U = sys.argv[1], os.environ['H'], os.environ['U']
if kind.startswith('scrapy'):
    import scrapy
    from scrapy.crawler import CrawlerProcess
    from scrapy.linkextractors import LinkExtractor
    from scrapy.spiders import CrawlSpider, Rule
    class Site(CrawlSpider):
        name, start_urls, allowed_domains = 'site', [H], [H.split('/')[2]]
        rules = [Rule(LinkExtractor(), follow=True)]
    o = {'ROBOTSTXT_OBEY': kind == 'scrapy-polite', 'DEPTH_LIMIT': 2, 'LOG_LEVEL': 'ERROR', 'CLOSESPIDER_TIMEOUT': 45, 'DOWNLOAD_DELAY': 0}
    if kind == 'scrapy-chrome': o['USER_AGENT'] = U
    p = CrawlerProcess(o); p.crawl(Site); p.start(); sys.exit()
import requests, urllib3
from bs4 import BeautifulSoup
urllib3.disable_warnings()
s = requests.Session(); s.verify = False
if kind in ('soup-chrome', 'soup-full', 'soup-careful', 'regex'): s.headers['User-Agent'] = U
if kind in ('soup-full', 'soup-careful'): # every header of a real Chrome navigation, copied
    s.headers.update({'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language': 'el-GR,el;q=0.9', 'Sec-Fetch-Site': 'same-origin', 'Sec-Fetch-Mode': 'navigate', 'Sec-Fetch-Dest': 'document', 'Sec-CH-UA': '"Chromium";v="141", "Google Chrome";v="141"', 'Sec-CH-UA-Platform': '"Windows"', 'Sec-CH-UA-Mobile': '?0'})
seen, todo = set(), [H]
while todo and len(seen) < 60:
    u = todo.pop(0)
    if u in seen: continue
    seen.add(u)
    try: r = s.get(u, timeout=10)
    except Exception as e: print(e); continue
    if 'html' not in r.headers.get('content-type', ''): continue
    if kind == 'regex': links = re.findall(r'<a[^>]+href=["\']([^"\']+)', r.text)
    else:
        links = []
        for a in BeautifulSoup(r.text, 'lxml').select('a[href]'):
            if kind == 'soup-careful' and any(e.has_attr('hidden') or 'display:none' in e.get('style', '').replace(' ', '') or '-10000px' in e.get('style', '') for e in [a, *a.parents] if e.name != '[document]'): continue
            links.append(a['href'])
    for l in links:
        l = urldefrag(urljoin(u, l))[0]
        if l.startswith(H): todo.append(l)
print(len(seen), 'pages')
