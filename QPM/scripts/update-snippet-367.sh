#!/bin/bash
#
# Update Snippet #367 with Debug Version
# Updates CBP Cart Price Adjustment snippet with comprehensive debug logging
#
# Usage: ./scripts/update-snippet-367.sh
#

set -e

# Configuration
SSH_KEY="$HOME/.ssh/kinsta_dev"
SSH_HOST="luxeonwo@35.184.103.173"
SSH_PORT="31754"
WP_PATH="www/luxeonworld_370/public"
SNIPPET_ID="367"
SNIPPET_FILE="code-snippets/cbp-cart-price-adjustment-debug.php"

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

echo -e "${YELLOW}=== Updating Snippet #367 with Debug Version ===${NC}\n"

# Check if snippet file exists
if [ ! -f "$SNIPPET_FILE" ]; then
    echo -e "${RED}Error: Snippet file not found: $SNIPPET_FILE${NC}"
    exit 1
fi

echo -e "${GREEN}✓${NC} Found snippet file: $SNIPPET_FILE"

# Read the PHP code and prepare it for command line
SNIPPET_CODE=$(cat "$SNIPPET_FILE")

# Escape the code for heredoc
ESCAPED_CODE=$(cat "$SNIPPET_FILE" | sed "s/'/'\\\\''/g")

echo -e "${YELLOW}→${NC} Connecting to server..."

# Update the snippet via SSH
ssh -i "$SSH_KEY" -p "$SSH_PORT" "$SSH_HOST" << EOF
cd $WP_PATH

echo "Current snippet status:"
wp snippet get $SNIPPET_ID --fields=id,name,active

echo ""
echo "Creating backup of current snippet..."
wp snippet export snippet-367-backup-\$(date +%Y%m%d-%H%M%S).json --include=$SNIPPET_ID

echo ""
echo "Updating snippet #$SNIPPET_ID..."
cat > /tmp/cbp-debug.php << 'PHPEOF'
$ESCAPED_CODE
PHPEOF

wp snippet update --id=$SNIPPET_ID \\
  --code="\$(cat /tmp/cbp-debug.php)" \\
  --name="CBP Cart Price Adjustment - DEBUG" \\
  --desc="Applies US tariff pricing to cart with comprehensive debug logging. Includes geolocation fallbacks and extensive error_log tracking."

rm /tmp/cbp-debug.php

echo ""
echo "Updated snippet status:"
wp snippet get $SNIPPET_ID --fields=id,name,active

echo ""
echo "Activating snippet..."
wp snippet activate $SNIPPET_ID

echo ""
echo "Final status:"
wp snippet get $SNIPPET_ID --fields=id,name,active,scope

echo ""
echo "✓ Snippet #$SNIPPET_ID updated successfully!"
echo ""
echo "To view debug logs, run:"
echo "  tail -f www/luxeonworld_370/logs/error.log | grep 'CBP DEBUG'"
EOF

echo ""
echo -e "${GREEN}=== Update Complete ===${NC}"
echo ""
echo -e "Next steps:"
echo -e "  1. Add products with tariffs to cart"
echo -e "  2. View cart page"
echo -e "  3. Monitor debug logs:"
echo -e "     ${YELLOW}ssh -i $SSH_KEY -p $SSH_PORT $SSH_HOST 'tail -f $WP_PATH/../logs/error.log | grep \"CBP DEBUG\"'${NC}"
echo ""
