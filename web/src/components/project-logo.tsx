import Image from "next/image";
import logo from "../assets/my-connect.png";

export default function ProjectLogo({ width = 54 }: { width?: number }) {
  return <Image src={logo} alt="MY CONNECT" width={width} height={Math.round(width * logo.height / logo.width)} loading="eager" />;
}
