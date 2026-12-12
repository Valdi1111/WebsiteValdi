; {{NAME}}
; exec node (what "npm run start" runs): node replaces bash, so Supervisor watches node itself and a stop waits for it
; to exit. node closes its browser and exits on SIGTERM (server.js); stopasgroup/killasgroup send the stop signal, and
; after stopwaitsecs the SIGKILL, to the whole process group, so no old node is left holding the port.
; startsecs: a start that exits within 10 seconds (e.g. the port is taken) counts as failed, and after startretries
; failures the program becomes FATAL instead of restarting forever.
[program:{{NAME}}]
command=/bin/bash -c 'source {{DEPLOY_HOME}}/.nvm/nvm.sh && nvm use default && exec node server.js'
directory={{APP_DIR}}/node-services
startsecs=10
autostart=true
autorestart=true
startretries=10
stopasgroup=true
killasgroup=true
user={{DEPLOY_USER}}
environment=NODE_ENV=production
redirect_stderr=true
stdout_logfile={{APP_DIR}}/var/log/%(program_name)s.log
