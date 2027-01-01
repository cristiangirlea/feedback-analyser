# The image with the two folders it writes owned by the user it runs as.
FROM caddy:2.11.9-alpine@sha256:003a97808e781aa9f7e75cc2f43d34d461099031faf5e20faefb9f61126836f0
RUN chown -R 65532:65532 /data /config
USER 65532:65532
