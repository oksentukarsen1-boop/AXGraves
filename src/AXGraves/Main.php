<?php

declare(strict_types=1);

namespace AXGraves;

use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\player\PlayerDeathEvent;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\utils\TextFormat as TF;

final class Main extends PluginBase implements Listener{
	/** @var array<string, array<string, mixed>> */
	private array $graves = [];
	protected function onEnable() : void{
		$this->saveDefaultConfig();
		$this->graves = $this->loadGraves();
		foreach($this->graves as $key => $grave){
			$world = $this->getServer()->getWorldManager()->getWorldByName($grave['world']);
			if($world !== null){
				$world->setBlock(new Vector3($grave['x'], $grave['y'], $grave['z']), VanillaBlocks::CHEST());
			}
		}
		$this->getServer()->getPluginManager()->registerEvents($this, $this);
	}

	protected function onDisable() : void{
		$this->saveGraves();
	}

	public function onPlayerDeath(PlayerDeathEvent $event) : void{
		$player = $event->getPlayer();
		if($player->isCreative()){ return; }

		$position = $player->getPosition();
		$world = $position->getWorld();
		$x = (int) floor($position->getX());
		$y = (int) max($world->getMinY() + 1, floor($position->getY()));
		$z = (int) floor($position->getZ());

		$blockPos = new Vector3($x, $y, $z);
		while($y < $world->getMaxY() - 1 && $world->getBlock($blockPos)->isSolid()){
			$y++;
			$blockPos = new Vector3($x, $y, $z);
		}

		$world->setBlock($blockPos, VanillaBlocks::CHEST());

		$drops = $event->getDrops();
		$items = [];
		foreach($drops as $item){
			$items[] = $this->serializeItem($item);
		}
		$event->setDrops([]);

		$xp = $event->getXpDrop();
		$event->setXpDrop(0);

		$key = $world->getFolderName() . ':' . $x . ':' . $y . ':' . $z;
		$this->graves[$key] = [
			'world' => $world->getFolderName(),
			'x' => $x,
			'y' => $y,
			'z' => $z,
			'owner' => $player->getUniqueId()->toString(),
			'ownerName' => $player->getName(),
			'items' => $items,
			'xp' => $xp,
			'created' => time()
		];
		$this->saveGraves();

		$player->sendMessage(TF::GOLD . 'Ваше имущество сохранено в могиле по координатам: ' . TF::WHITE . "$x, $y, $z");
	}

	public function onInteract(PlayerInteractEvent $event) : void{
		if($event->getAction() !== PlayerInteractEvent::RIGHT_CLICK_BLOCK){ return; }
		$block = $event->getBlock();
		$player = $event->getPlayer();
		$key = $this->blockKey($block);
		if(!isset($this->graves[$key])){ return; }

		$grave = $this->graves[$key];
		if($grave['owner'] !== $player->getUniqueId()->toString()){
			$player->sendMessage(TF::RED . 'Эта могила принадлежит игроку ' . $grave['ownerName']);
			$event->cancel();
			return;
		}

		$event->cancel();
		$items = [];
		foreach($grave['items'] as $serialized){
			$item = $this->deserializeItem($serialized);
			if($item !== null){ $items[] = $item; }
		}

		if(count($items) > 0){
			$overflow = $player->getInventory()->addItem(...$items);
			if(count($overflow) > 0){
				foreach($overflow as $item){
					$world = $block->getPosition()->getWorld();
					$world->dropItem($block->getPosition()->add(0.5, 1, 0.5), $item);
				}
			}
		}

		if(($grave['xp'] ?? 0) > 0){
			$player->getXpManager()->addXp((int) $grave['xp']);
		}

		$world = $block->getPosition()->getWorld();
		$world->setBlock($block->getPosition(), VanillaBlocks::AIR());
		unset($this->graves[$key]);
		$this->saveGraves();
		$player->sendMessage(TF::GREEN . 'Могила открыта. Предметы и опыт получены.');
	}

	public function onBreak(BlockBreakEvent $event) : void{
		$key = $this->blockKey($event->getBlock());
		if(isset($this->graves[$key])){
			$event->cancel();
		}
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		if(!$sender instanceof Player){
			$sender->sendMessage('Эту команду может выполнить только игрок.');
			return true;
		}
		$count = 0;
		foreach($this->graves as $grave){
			if($grave['owner'] === $sender->getUniqueId()->toString()){
				$count++;
				$sender->sendMessage(TF::YELLOW . 'Могила: ' . TF::WHITE . $grave['world'] . ' ' . $grave['x'] . ' ' . $grave['y'] . ' ' . $grave['z']);
			}
		}
		if($count === 0){ $sender->sendMessage(TF::GRAY . 'У вас нет могил.'); }
		return true;
	}

	private function blockKey(Block $block) : string{
		$position = $block->getPosition();
		return $position->getWorld()->getFolderName() . ':' . $position->getFloorX() . ':' . $position->getFloorY() . ':' . $position->getFloorZ();
	}

	private function loadGraves() : array{
		$file = $this->getDataFolder() . 'graves.json';
		if(!is_file($file)){ return []; }
		$data = json_decode(file_get_contents($file), true);
		return is_array($data) ? $data : [];
	}

	private function saveGraves() : void{
		@mkdir($this->getDataFolder(), 0777, true);
		file_put_contents($this->getDataFolder() . 'graves.json', json_encode($this->graves, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
	}

	private function serializeItem(Item $item) : array|string{
		if(method_exists($item, 'jsonSerialize')){
			$data = $item->jsonSerialize();
			if(is_array($data)){ return $data; }
		}
		return base64_encode(serialize($item));
	}

	private function deserializeItem(array|string $data) : ?Item{
		if(is_array($data) && method_exists(Item::class, 'jsonDeserialize')){
			try{ return Item::jsonDeserialize($data); }catch(\Throwable){ }
		}
		if(is_string($data)){
			try{
				$item = unserialize(base64_decode($data));
				return $item instanceof Item ? $item : null;
			}catch(\Throwable){ return null; }
		}
		return null;
	}
}
