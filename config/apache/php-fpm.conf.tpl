[global]
pid = /tmp/php-fpm.pid
error_log = /tmp/php-fpm.log
daemonize = yes

[www]
user = __FPM_USER__
group = __FPM_GROUP__
listen = 127.0.0.1:9000
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
clear_env = no
catch_workers_output = yes
