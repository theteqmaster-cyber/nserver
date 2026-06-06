#!/bin/bash
# start_nserver.sh
# Run NServer as a background service on port 8765

cd /home/mphatic/Desktop/nserver
nohup php -S 0.0.0.0:8765 > nserver.log 2>&1 &
echo "NServer started on port 8765"
