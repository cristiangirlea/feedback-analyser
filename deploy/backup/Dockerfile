# The same image as the server: its pg_dump and pg_restore match the server.
FROM pgvector/pgvector:0.8.7-pg16@sha256:484e838076e04939d27d3e176e91c86eea96236126023be8d3059761122e579f
# The folder is made here so that the volume mounted on it starts owned by the user the service runs as.
RUN mkdir /backups && chown 999:999 /backups
COPY --chmod=0755 backup.sh restore.sh verify.sh import.sh loop.sh health.sh /usr/local/bin/
USER 999:999
ENTRYPOINT []
CMD ["loop.sh"]
