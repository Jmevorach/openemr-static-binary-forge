<VirtualHost *:__PORT__>
    DocumentRoot "__DOCROOT__"
    DirectoryIndex index.php index.html

    ScriptAlias /cgi-bin/ "__CGI_DIR__/"
    <Directory "__CGI_DIR__">
        AllowOverride None
        Options +ExecCGI -MultiViews
        Require all granted
    </Directory>

    <Directory "__DOCROOT__">
        Options -Indexes +FollowSymLinks +ExecCGI
        AllowOverride All
        Require all granted
        Action application/x-httpd-php /cgi-bin/php-wrapper.cgi
        AddHandler application/x-httpd-php .php
    </Directory>

    ErrorLog "__LOG_DIR__/openemr_error.log"
    CustomLog "__LOG_DIR__/openemr_access.log" common
</VirtualHost>
