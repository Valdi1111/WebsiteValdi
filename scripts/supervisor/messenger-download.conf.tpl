; {{NAME}} ({{NUMPROCS}} processes, long-running jobs: downloads, EPUBCheck runs, copies of files)
; stopwaitsecs: a stop or restart sends SIGTERM to the worker only, which finishes its current job (its yt-dlp or java
; child keeps running) and then exits. killasgroup: if the job takes longer than stopwaitsecs, the final SIGKILL also
; reaches the child, so no yt-dlp or java is left running alone. No stopasgroup: it would send SIGTERM to the child at
; once and abort the job.
[program:{{NAME}}]
command=php bin/console messenger:consume {{QUEUE}} -vv {{OPTIONS}}
directory={{APP_DIR}}
numprocs={{NUMPROCS}}
startsecs=0
autostart=true
autorestart=true
startretries=10
stopwaitsecs=1800
killasgroup=true
user={{WORKER_USER}}
umask=0002
process_name=%(program_name)s_%(process_num)02d
redirect_stderr=true
stdout_logfile={{APP_DIR}}/var/log/%(program_name)s_%(process_num)02d.log
